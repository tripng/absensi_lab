# Rekey database: primary key `rfid_card` menjadi `uid` + store API kartu

## 1. Tujuan

Mengubah identitas fisik tabel `rfid_card` dari PK `id` int menjadi **PK `uid` (string)**, mengganti kolom `pengguna_id` dengan **kolom pemilik `nisn`** yang berisi `nisn` (kartu siswa) atau `nip` (kartu guru) — pilihan user "rombak penuh": kolom `id` dihapus, dan karena `log_akses.rfid_id` FK ke `rfid_card.id` (plus unique `scan_unik` dan kontrak ingest `POST /api/log-akses/batch` yang menerima `rfid_id` int), `log_akses` ikut berubah menjadi **kunci `uid` (string, FK ke `rfid_card.uid`, backfill otomatis)**. Di atas bentuk baru itu, dibuat **store API** `POST /api/rfid-card` dengan pola batch yang sudah bermutu, resepnya sama punya `POST /api/kelas`: payload `data[]`, insert transaksional, dedup by unique key, respons `{inserted, duplicates, total_received}`. Perubahan lewat satu migration baru per preseden AGENT.md #2 (migration lama tidak disentuh), tanpa dependency baru. Guru tetap didukung penuh: seeder kartu guru `DEV-RFID-0001`, fitur "Kartu Tamu" di AbsensiController, panel tamu, dan view `v_scan_lookup` semua tetap hidup via kolom pemilik `nisn`-or-`nip`.

## 2. Keputusan yang dikunci

1. **Rombak penuh (diputus user):** `rfid_card.id` **dihapus**; PK baru = `uid` → `varchar(50)` NOT NULL (dev seed `DEV-RFID-0001` = 12 char; 50 ruang aman); unique index lama pada `uid` dilepas dan digantikan PK.
2. **`rfid_card.nisn` dipertahankan sebagai kolom pemilik (diputus user: "kolom pemilik nisn or nip").** Nama kolom mengikuti tugas (`pengguna_id` → `nisn`); untuk kartu guru isinya `nip` guru — validasi dan lookup sebagai akibat hanya bisa di level aplikasi, karena MySQL tidak punya FK polymorph. `nisn` nullable (kartu boleh belum terdaftar ke orang mana pun).
3. **Backfill migration:** kolom `nisn` diisi dari pemilik lama — `COALESCE(siswa.nisn, guru.nip)` di-resolve dari `pengguna_id` saat kolom masih ada. Data dev nyata tidak membutuhkan SQL manual.
4. **`log_akses` ikut kunci `uid` (diputus: rombak penuh):**
   - kolom `log_akses.rfid_id` (int) di-rename/ubah jadi **`uid` varchar(50)**, di-backfill dari `rfid_card.uid` (join via id lama sebelum di-drop);
   - unique `scan_unik` jadi `(uid, lokasi_id, waktu_scan)` — arti "satu scan unik per kartu lokasi waktu" tidak berubah;
   - FK baru `log_akses.uid → rfid_card.uid` cascade;
   - **kontrak ingest `POST /api/log-akses/batch` berubah**: payload item `rfid_id` → `uid` (breaking ke aplikasi scanner eksternal — sengaja, konsekuensi rombak penuh);
   - PK `log_akses.id` sendiri **tetap** int AI (tabel log event saat ini tidak berubah identitasnya); urutan endpoint `GET /api/data/log-akses` (`id` menurun) tidak berubah.
5. **View `v_scan_lookup` direkonstruksi**: `LEFT JOIN rfid_card r ON r.nisn = COALESCE(s.nisn, g.nip)` — kartu tetap bisa dicari dari kartunya sembarang sangatnya (pengguna dapat nisn/nip via join siswa/guru yang dipertahankan); kolom keluaran view tidak berubah (`pengguna_id` tetap dari `p.id`, `uid`, `nisn`, `nip`, …).
6. **Store API `POST /api/rfid-card`** (auth:sanctum): payload `{"data":[{"uid":"…","nisn":"…"}]}` — `uid` required string; `nisn` optional string yang HARUS cocok `siswa.nisn` ATAU `guru.nip` (validasi app-level, mismatch = 422); `status` optional `Rule::in` (`aktif|hilang|nonaktif`, default `aktif`); `tanggal_terdaftar` optional. Kartu tanpa pemilik (`nisn` kosong) diizinkan — kartu baru yang menunggu registrasi. Semantik tambah-murni + dedup (sama dengan store API lain): duplicate bila `uid` sudah ada di DB atau diulang dalam payload — dihitung, bukan error; batch 500/transaksi; respons persis `{inserted, duplicates, total_received}`.
7. **Rangkaian model**: `RfidCard` PK `uid` (`$keyType='string'`, `$incrementing=false`; fillable `uid`, `nisn`, `status`, `tanggal_terdaftar`; relation `pengguna()` Dihapus — polymorph tidak ada bentuk Eloquent-nya); `LogAkses.rfidCard()` → `belongsTo(RfidCard, 'uid', 'uid')`.
8. **Konsumen join di-downgrade**: `DataController` dan `AbsensiController` yang mengambil `p.tipe/p.nama/p.foto_path` via join `pengguna p ON p.id = r.pengguna_id` sekarang ambil dari `v_scan_lookup` (kolomnya tersedia di view lewat join siswa/guru); penghitungan "Kartu Siswa/Kartu Tamu" join `siswa.s.nisn = r.nisn` / `guru.g.nip = r.nisn`.
9. **Batasan skema dibaca preseden tugas kemarin** (diputus user): migration lama tabu, migration baru diizinkan. `down()` mengembalikan struktur lengkap (kolom id baru, relasi via kolom nisn/pemilik-backfill), **tetapi nilai `rfid_card.id` historis tidak dapat dipulihkan** — down meregenerasi id sekuensial; data yang masuk setelah up() tidak dipulihkan hubungannya dengan int lama.
10. **Test lama merah sementara di way** — commit 1–2 membuat `LogAksesApiTest`/`DataApiTest` gagal sampai commit 4 (interim merah sengaja: re-key breaking by nature, sama dengan pola tugas siswa yang sudah disetujui). Verifikasi per commit pakai migrate + tinker; "green" penuh klaim di akhir.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| buat | `database/migrations/2026_11_10_000003_rekey_rfid_card_to_uid.php` — up() + down() (backfill nisn, rename log_akses.rfid_id → uid, drop id, PK uid, FK baru, rekonstruksi `v_scan_lookup`) |
| ubah | `app/Models/RfidCard.php` — PK uid, hapus relation pengguna, fillable baru |
| ubah | `app/Models/LogAkses.php` — relation `rfidCard()` pakai uid |
| buat | `app/Http/Requests/StoreRfidCardBatch.php` — validasi payload store |
| ubah | `app/Http/Requests/StoreLogAksesBatch.php` — `data.*.rfid_id` → `data.*.uid` (string, `exists:rfid_card,uid`) |
| ubah | `app/Http/Controllers/Api/LogAksesController.php` — `storeBatch` pakaitan uid (docblock, dedup combo, insert) |
| ubah | `app/Http/Controllers/Api/DataApiController.php` — method `rfidCard()` saja (orderBy uid; row tidak lagi punya id/pengguna_id) |
| ubah | `app/Http/Controllers/Api/MasterStoreController.php` — TAMBAH method `rfidCard()` (method siswa/kelas/enrollments tidak diubah) |
| ubah | `app/Http/Controllers/DataController.php` — 2 join `r.id = la.rfid_id` → `r.uid = la.uid`; join `pengguna` via rfid dilepas (kolom dari `v_scan_lookup`) |
| ubah | `app/Http/Controllers/AbsensiController.php` — join + stat kartu sama |
| ubah | `routes/api.php` — 1 route `POST /api/rfid-card` di grup sanctum (rute lain tetap) |
| ubah | `database/seeders/MasterTablesSeeder.php` — insert rfid_card pakaitan `nisn` = nip guru (shared-pk pengguna id tidak ada lagi) |
| ubah | `tests/Feature/Api/LogAksesApiTest.php` — payload `rfid_id` → `uid` string |
| ubah | `tests/Feature/Api/DataApiTest.php` — field antisipasi `rfid-card` (`uid`,`nisn`,`status`) & log-akses-relasi |
| ubah | `tests/Feature/Api/StoreApiTest.php` — tambah kasus store rfid-card (sukses, duplikat, 422 nisn yang tidak cocok, 401) |
| ubah | `resources/docs/openapi.yaml` — `/api/log-akses/batch` payload uid, `/api/data/rfid-card` & `/api/data/log-akses` bentuk baru, path `/api/rfid-card` lengkap |
| ubah | `plan.md` (root) — checklist progres saat implementasi |

## 4. File yang TIDAK boleh diubah

- `composer.json`, `package.json` (aturan keras AGENT.md)
- **Seluruh migration yang sudah ada** (termasuk rekey siswa kemarin) — hanya ditambah lewat file baru
- Model lain (`Siswa`, `Pengguna`, `StudentEnrollment`, `Guru`, `Kelas`, `AcademicYear`, dst.) — bentuk tabel siswa/guru/pengguna tidak berubah di tugas ini
- Controller yang tidak disebut di kolom `boleh` di atas: `MasterDataController`, `StudentEnrollmentController`, `AuthTokenController`, dan method `kelas()`/`siswa()`/`enrollments()` di `MasterStoreController`
- FormRequest lain (`StoreKelasBatch`, `StoreSiswaBatch`, `StoreEnrollmentBatch`, `IssueAppTokenRequest`)
- `database/seeders/` selain `MasterTablesSeeder.php`
- `resources/js/**` (frontend tidak menyentuh kolom rfid — pemetaan kartu ditangani sisi server), `public/build/**`, `strapi/**`
- `config/**`, `.env*`, `routes/web.php` (rute API lain tetap)
- test lain: `DataApiSiswaQueryTest`, `StudentEnrollmentTest`, `AuthTokenTest`, `OpenApiDocsTest`, `ManagementClassTest`, `MasterDataBugFixTest`, `MasterDataTest` — harus hijau tanpa edit
- Data nyata MySQL dev — hanya tidiubah lewat backfill migration yang dikontrol

## 5. Tugas atomik (masing-masing satu commit, maks 6)

- [x] 1. **feat(db): rekey rfid_card ke uid + log_akses ikut uid** — migration baru (urutan up: drop FK `log_akses_rfid_id_foreign`; add+backfill `rfid_card.nisn`; alter/backfill/rename `log_akses.rfid_id` → `uid`; drop id + PK lama, alter uid → varchar(50), PK uid; FK baru `log_akses.uid → rfid_card.uid`; rekonstruksi view) + down() yang memulihkan struktur (id baru sekuensial, pengguna_id di-backfill dari siswa/guru) + model `RfidCard` & `LogAkses`. Verifikasi commit: `php artisan migrate` (dev) + `php artisan migrate:fresh --seed` + tinker (§6). Test interim merah — normal.
- [x] 2. **feat(api): konsumen mengikuti bentuk baru** — `LogAksesController::storeBatch` (payload `uid`), `StoreLogAksesBatch`, `DataApiController::rfidCard()` (orderBy uid), `DataController` & `AbsensiController` (join baru, kartu siswa/tamu hitung via siswa/guru nisn/nip), `MasterTablesSeeder`. Verifikasi: migrate + tinker, masih merah test lama.
- [x] 3. **feat(api): POST /api/rfid-card** — `MasterStoreController::rfidCard()` + `StoreRfidCardBatch` + route (`auth:sanctum`) + entri spec `/api/rfid-card` di `openapi.yaml` **di commit yang sama** (guard `OpenApiDocsTest` harus punya kebersamaan spec↔route). Verifikasi: `php artisan test --filter=OpenApiDocsTest` tetap hijau.
- [x] 4. **test(api): realign & cakup** — `LogAksesApiTest` (payload uid, unknown uid 422), `DataApiTest` (field baru), `StoreApiTest` (kasus store rfid: insert sukses, duplicate pre-existing & dalam-payload, 422 nisn tak cocok siswa maupun guru, 422 status invalid, 401 tanpa token). Verifikasi commit: **suite penuh hijau** (baseline 119 test / 759 assertions + tambahan).
- [x] 5. **docs(api): openapi.yaml lengkap** — lengkapi `/api/log-akses/batch`, `/api/data/rfid-card`, `/api/data/log-akses`, contoh response; bump `info.version` satu minor. Verifikasi: `php artisan test --filter=OpenApiDocsTest`.
- [x] 6. **docs(plan): tutup checklist** — centang progres di `plan.md` + catat hasil verifikasi penuh (migrate, suite, e2e curl).

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 0. Negatif-cek: migration lama benar-benar tidak disentuh
git status --short database/migrations/   # hanya file baru 2026_11_10_000003_* yang menambah

# 1. Migration — up & down pada DB dev
php artisan config:clear
php artisan migrate                            # data dev nyata; backfill nisn dan log_akses.uid harus lengkap
php artisan migrate:fresh --seed               # jalur sejak nol + seeder bentuk baru

# 1b. rollback round-trip (struktur kembali; id dio-backfill sekuensial)
php artisan migrate:rollback --step=1 && php artisan migrate

# 1c. Tinker — bentuk skema & data
php artisan tinker --execute="
  echo json_encode(Illuminate\Support\Facades\Schema::getIndexes('rfid_card')).PHP_EOL;
  echo 'rfid='.App\Models\RfidCard::count().' nisn-terisi='.App\Models\RfidCard::whereNotNull('nisn')->count()
    .' / log='.App\Models\LogAkses::count().PHP_EOL;
"

# 2. Style
./vendor/bin/pint --test \
  database/migrations/2026_11_10_000003_rekey_rfid_card_to_uid.php \
  app/Models/RfidCard.php app/Models/LogAkses.php \
  app/Http/Requests/StoreRfidCardBatch.php app/Http/Requests/StoreLogAksesBatch.php \
  app/Http/Controllers/Api/LogAksesController.php \
  app/Http/Controllers/Api/DataApiController.php \
  app/Http/Controllers/Api/MasterStoreController.php \
  app/Http/Controllers/DataController.php app/Http/Controllers/AbsensiController.php \
  tests/Feature/Api/LogAksesApiTest.php tests/Feature/Api/DataApiTest.php tests/Feature/Api/StoreApiTest.php

# 3. Suite penuh + guard spec↔route
php artisan test
php artisan test --filter=OpenApiDocsTest

# 4. Frontend TIDAK DIJALANKAN — resources/js tidak diubah di tugas ini (lihat §4)

# 5. End-to-end (server hidup; token diambil ulang karena migrate:fresh menghapus token lama)
php artisan serve

TOKEN=$(curl -s -X POST http://127.0.0.1:8000/api/auth/token \
  -H 'Content-Type: application/json' \
  -d '{"username":"api","password":"apiMAN1kota"}' \
  | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"];')

# 5a. GET rfid-card — row kini uid/nisn tanpa id/pengguna_id
curl -s "http://127.0.0.1:8000/api/data/rfid-card" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); foreach(array_slice($r["data"],0,3) as $x) echo $x["uid"]." nisn-or-nip=".var_export($x["nisn"],true).PHP_EOL;'

# 5b. Store kartu baru (pemilik siswa) → dipakai lagi ke ingest log
curl -s -X POST http://127.0.0.1:8000/api/rfid-card \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"uid":"A1B2C3D4","nisn":"0061234567"}]}'

# 5c. Ingest log_akses PAKAI UID (bukan int) → inserted=1
curl -s -X POST http://127.0.0.1:8000/api/log-akses/batch \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d "{\"data\":[{\"uid\":\"A1B2C3D4\",\"lokasi_id\":1,\"jenis\":\"masuk\",\"waktu_scan\":\"$(date +%s)\",\"status\":\"berhasil\"}]}"

# 5d. Hitung akhir via tinker: kartu A1B2C3D4 punya log; kartu guru seed milik nip yang valid
php artisan tinker --execute="
  echo 'kartu='.App\Models\RfidCard::count()
    .' log-keyed-uid='.DB::table('log_akses')->where('uid','A1B2C3D4')->count()
    .' guru-pemilik='.App\Models\RfidCard::whereIn('nisn', App\Models\Guru::pluck('nip'))->count().PHP_EOL;"
```

## 7. Di luar cakupan

- Struktur/relasi `pengguna`, `siswa`, `guru`, `student_enrollments` (bentuk rekey siswa kemarin) — kartu hanya di-backfill dari bentuk existing, tanpa mengubah satu pun tabel master
- Modifikasi endpoint store `kelas`/`siswa`/`student-enrollments` yang sudah ada, atau endpoint auth/health
- Registrasi kartu via UI (frontend), atau ops "ubah pemilik kartu" (tidak ada patch endpoint)
- Historis pull-down value rfid_card.id lama — tidak dipulihkan di `down()` (id regenerasi)
- Frontend React seluruhnya, `resources/js/**`, `strapi/**`
- Pembersihan data manual di DB nyata di luar backfill migration
- Cursor-based pagination, index tambahan di luar yang migration butuhkan

## 8. Pertanyaan terbuka (jangan ditebak)

1. **Nama kolom pemilik `nisn` menampung `nip` untuk kartu guru** — nama jujur lebih baik tapi terpisah, tugas menyebut "pengguna_id → nisn" dan kamu memilih kolom tunggal nisn-or-nip, jadi nama `nisn` dibaca. Kalau mau diganti (`kunci_pemilik`) sampaikan sebelum tugas 1 jalan.
2. **Konsumen eksternal `/api/log-akses/batch`** — kontrak kirim `rfid_id` int ganti `uid` string (breaking). Kapan scanner app siap berpindah? Ada jendela kompatibilitas (terima dua-duanya sementara) yang diinginkan?
3. **Panjang `varchar`**: `uid varchar(50)`, `nisn varchar(20)` — ok atau ingin pas الوزared lain?
4. **Kartu tanpa pemilik (`nisn` null) diizinkan** di store API — atau business rule melarang? dipilih melayani kartu belum registrasi; bisa diubah bila ada aturan.
5. **Data dev nyata**: `log_akses` rows existing di-backfill dari kartu yang VALID (fk konsisten); baris log yang menunjuk kartu hilang tak seharusnya ada (FK lama menjamin). Konfirmasi bahwa DB dev sehat — atau `migrate:fresh --seed` dianggap opsional.

## 9. Hasil verifikasi penuh (tugas #6)

Dijalankan pada 2026-11-10 di DB dev `absensi_lab`.

- **Migration lama tidak disentuh**: `git status --short database/migrations/` bersih; satu-satunya migration baru adalah `2026_11_10_000003_rekey_rfid_card_to_uid.php`.
- **`php artisan config:clear`** → `INFO Configuration cache cleared successfully.`
- **`php artisan migrate`** → `INFO Nothing to migrate.`
- **`php artisan migrate:fresh --seed`** → seluruh migration + `MasterTablesSeeder` & `StudentEnrollmentSeeder` sukses.
- **Rollback round-trip** → `migrate:rollback --step=1` menjalankan `2026_11_10_000003_rekey_rfid_card_to_uid` (108 ms), lalu `migrate` menjalankannya kembali (104 ms).
- **Tinker skema/data**:
  ```
  [{"name":"primary","columns":["uid"],"type":"btree","unique":true,"primary":true},
   {"name":"rfid_card_status_index","columns":["status"],"type":"btree","unique":false,"primary":false}]
  rfid=1 nisn-terisi=1 / log=0
  ```
- **`pint --test`** pada semua file yang diubah → `{"tool":"pint","result":"passed"}`.
- **Suite penuh (`php artisan test`)** → `124 passed (779 assertions)`, durasi 3.48s.
- **Guard OpenAPI (`php artisan test --filter=OpenApiDocsTest`)** → `3 passed (52 assertions)`, durasi 0.98s.
- **E2E curl** (server `127.0.0.1:8000`, token baru dari `POST /api/auth/token`):
  - `GET /api/data/rfid-card` → `DEV-RFID-0001 nisn-or-nip='198001012005011001'` (baris tanpa `id`/`pengguna_id`).
  - `POST /api/rfid-card` `{"data":[{"uid":"A1B2C3D4","nisn":"0061234567"}]}` → `{"success":true,"message":"All records inserted successfully.","inserted":1,"duplicates":0,"total_received":1}`.
  - `POST /api/log-akses/batch` dengan `uid` → `{"success":true,"message":"All records inserted successfully.","inserted":1,"duplicates":0,"total_received":1}`.
  - Tinker akhir → `kartu=2 log-keyed-uid=1 guru-pemilik=1`.

Status: seluruh 6 tugas atomik selesai dan hijau.
