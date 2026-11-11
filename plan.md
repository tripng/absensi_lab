# Perbaikan: store guru harus selalu menambah baris `pengguna` (seperti api siswa)

## 1. Tujuan

Menjamin setiap item yang masuk lewat `POST /api/guru` menambah **pasangan baris lengkap**: satu `pengguna` (`tipe=guru`, berisi `nama`, `foto_path`, `status_aktif`) dan satu `guru` (`nip`, `jabatan`, shared-PK `guru.id = pengguna.id`) — semantik yang sama dengan `POST /api/siswa`. Namun hasil pemeriksaan (commit `85b559c`, test `StoreApiTest` 24/86 hijau, DB dev 7 guru ↔ 7 `pengguna(tipe=guru)` dengan nol orphan) menunjukkan **perilaku itu sudah ada di kode dan teruji**, sehingga tugas nyatanya adalah *diagnosis-pertama*: mereproduksi persis skenario yang kamu alami, menemukan di mana pengamatan "pengguna tidak ditambah" meleset (kandidat: server lama yang belum me-restart kode, nip yang sudah terdaftar sehingga dihitung `duplicates` dan memang sengaja tidak dibuatkan baris, atau observasi lewat panel/tabel lain), dan **baru memperbaiki kode bila reproduksi membuktikan ada bug nyata**. Tanpa dependency baru, tanpa perubahan skema.

## 2. Keputusan yang dikunci

1. **Diagnosis-pertama (diputus sekarang):** tidak ada perubahan kode sebelum reproduksi e2e (Tugas 1) membuktikan kegagalan. Bukti sementara justru menunjukkan perilaku sudah benar di tiga lapis: kode sumber, test fitur, dan data dev nyata.
2. **Semantik tetap tambah murni, bukan upsert.** Item dengan `nip` yang sudah ada di DB **sengaja** dihitung `duplicates` dan dilewati — baris `pengguna` memang **tidak** dibuat untuk duplikat. Bila pengamatanmu berasal dari `nip` yang sudah terdaftar (mis. guru hasil seed), itu perilaku sesuai desain, bukan bug. Kalau yang diinginkan "nip sudah ada → perbarui nama/foto", itu tugas terpisah dan tidak masuk plan ini.
3. **Kandidat penyebab yang akan diuji secara eksplisit** (urutan pengecekan Tugas 1):
   - (a) server `php artisan serve` yang masih memproses kode lama — harus di-restart setelah commit `85b559c`;
   - (b) request dilayani checkout/branch lain (mis. `master`) yang belum punya commit guru;
   - (c) `nip` yang dikirim sudah ada → 422 tidak, tapi `inserted=0, duplicates=1` → tanpa baris baru (by design);
   - (d) baris `pengguna` sebenarnya terbentuk, tapi pengamatan lewat tempat yang tidak menampilkannya (tabel lain, panel, cache).
4. **Bila reproduksi membuktikan bug di kode**, perbaikan dibatasi di `MasterStoreController::guru()` / `StoreGuruBatch` / `StoreApiTest` saja — tidak menyebar ke file lain, dan satu commit per tugas.
5. **Test regresi wajib** untuk setiap skenario yang terbukti gagal, ditambahkan di `StoreApiTest` pada commit yang sama dengan fix-nya.
6. **Guard spec↔route tetap** — bila perilaku berubah bentuk (payload/response), `openapi.yaml` disesuaikan di commit yang sama; bila hanya bug internal, spec tidak berubah.

## 3. File yang boleh diubah / dibuat

Semua file kode di bawah ini **kondisional pada hasil diagnosis Tugas 1**; bila Tugas 1 membuktikan perilaku sudah benar, tidak ada satupun yang disentuh:

| Aksi | File |
|---|---|
| ya | `plan.md` (root) — checklist progres + hasil diagnosis |
| kondisional | `app/Http/Controllers/Api/MasterStoreController.php` — hanya method `guru()` |
| kondisional | `app/Http/Requests/StoreGuruBatch.php` |
| kondisional | `tests/Feature/Api/StoreApiTest.php` — kasus regresi sesuai temuan |
| kondisional | `resources/docs/openapi.yaml` — hanya bila bentuk payload/response berubah |

## 4. File yang TIDAK boleh diubah

- `composer.json`, `package.json` (aturan keras AGENT.md)
- Seluruh `database/migrations/**`, `database/seeders/**`, `app/Models/**` — skema, seed, dan model tidak tersentuh
- `app/Http/Controllers/MasterDataController.php` (CRUD web guru — jalurnya juga sudah membuat pengguna) dan semua controller lain: `DataApiController`, `LogAksesController`, `AuthTokenController`, `DataController`, `AbsensiController`
- Method `kelas()`/`siswa()`/`rfidCard()`/`enrollments()` di `MasterStoreController`
- `routes/api.php` dan `routes/web.php` — route `POST /api/guru` di grup sanctum sudah benar
- FormRequest lain (`StoreKelasBatch`, `StoreSiswaBatch`, `StoreEnrollmentBatch`, `StoreRfidCardBatch`, `StoreLogAksesBatch`, `IssueAppTokenRequest`)
- `config/**`, `.env*`, `resources/js/**`, `public/build/**`, `strapi/**`
- Test lain selain `StoreApiTest.php` (`OpenApiDocsTest`, `DataApiTest`, `LogAksesApiTest`, `DataApiSiswaQueryTest`, `StudentEnrollmentTest`, `MasterDataTest`, `ManagementClassTest`, `MasterDataBugFixTest`) — wajib tetap hijau tanpa edit

## 5. Tugas atomik (masing-masing satu commit, maks 6)

- [x] 1. **Diagnosis e2e (tanpa commit — hanya verifikasi per §6):** restart `php artisan serve` di checkout branch `api`, hitung baris `pengguna(tipe=guru)` sebelum & sesudah satu POST dengan **nip baru**, bandingkan. Skenario diperkaya dengan kasus nip yang sudah ada (harus `duplicates=1`, bukan bug). Hasil tugas ini menentukan apakah Tugas 2–3 dieksekusi atau plan ditutup dengan kesimpulan "perilaku sudah benar".
  - **Hasil:** perilaku sudah benar (`before=0 → after=1`, `guru.id == pengguna.id`, nol orphan; nip duplikat → `duplicates=1`). Tidak ada bug; tanpa commit.
- [x] 2. **[kondisional] fix(api): perbaiki `guru()` sesuai temuan + regresi** — perubahan sekecil mungkin di method `guru()` (dan `StoreGuruBatch` bila validasinya salah) + kasus regresi di `StoreApiTest` yang mereproduksi persis skenario yang terbukti gagal. Verifikasi commit: `php artisan test --filter=StoreApiTest` hijau, suite penuh hijau.
  - **Hasil:** DILEWATI — prasyarat "reproduksi membuktikan kegagalan" tidak terpenuhi.
- [x] 3. **[kondisional] docs(api): sesuaikan spec bila bentuk payload/response berubah** — `openapi.yaml` di commit yang sama konsepnya dengan fix; bump versi minor bila ada perubahan kontrak. Verifikasi: `php artisan test --filter=OpenApiDocsTest`.
  - **Hasil:** DILEWATI — payload/response tidak berubah (`git diff resources/docs/openapi.yaml` kosong).
- [x] 4. **docs(plan): tutup checklist** — catat hasil diagnosis (atau fix) + hasil verifikasi penuh di `plan.md`. Commit ini selalu jalan.
  - **Hasil:** SELESAI — commit ini; rincian di §9.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Diagnosis — server HARUS baru di-restart (kandidat penyebab #1)
php artisan serve
# Token lama di .env (SCAN_APP_TOKEN) tidak valid setelah migrate:fresh (401);
# ambil token baru lewat endpoint auth.
TOKEN=$(curl -s -X POST http://127.0.0.1:8000/api/auth/token \
  -H 'Content-Type: application/json' \
  -d '{"username":"api","password":"apiMAN1kota"}' \
  | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"];')

# 1a. Hitung sebelum
BEFORE=$(php artisan tinker --execute="echo DB::table('pengguna')->where('tipe','guru')->count();")

# 1b. POST guru dengan NIP BARU (ganti nip di bawah bila sudah pernah dipakai)
curl -s -X POST http://127.0.0.1:8000/api/guru \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama":"Guru Uji Pengguna","nip":"199901012026011001","jabatan":"Guru Fisika","status_aktif":"aktif"}]}'
# → INSERTED=1 harusnya; lalu:

AFTER=$(php artisan tinker --execute="echo DB::table('pengguna')->where('tipe','guru')->count();")
echo "before=$BEFORE after=$AFTER"   # HARUS after = before + 1

# 1c. Bukti pasangan: guru 199901012026011001 harus punya pengguna dengan tipe=guru
php artisan tinker --execute="
  \$g = App\Models\Guru::where('nip','199901012026011001')->first();
  echo 'guru id='.\$g->id.' pengguna_id='.\$g->pengguna->id.' tipe='.\$g->pengguna->tipe.' nama='.\$g->pengguna->nama.PHP_EOL;"

# 1d. Kasus nip SUDAH ADA → duplicates=1, tanpa baris baru (perilaku by design)
curl -s -X POST http://127.0.0.1:8000/api/guru \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama":"Guru Uji Pengguna","nip":"199901012026011001"}]}'
# → {"inserted":0,"duplicates":1,"total_received":1}

# 2. Test fitur + guard spec (tetap wajib hijau)
php artisan test --filter=StoreApiTest
php artisan test --filter=OpenApiDocsTest

# 3. Suite penuh (baseline 130 test / 807 assertions; tidak ada kasus baru karena tanpa fix)
php artisan test

# 4. Style — hanya file yang disentuh (skip bila tidak ada fix kode)
./vendor/bin/pint --test \
  app/Http/Controllers/Api/MasterStoreController.php \
  app/Http/Requests/StoreGuruBatch.php \
  tests/Feature/Api/StoreApiTest.php
```

## 7. Di luar cakupan

- Upsert/patch/hapus guru atau pengguna mana pun (termasuk "nip sudah ada → update nama/foto" — tugas terpisah bila diinginkan)
- Perubahan skema, migration, seed, dependency
- Endpoint store lain (`kelas`, `siswa`, `student-enrollments`, `rfid-card`, `log-akses`) dan endpoint auth/GET
- CRUD web guru di `MasterDataController`
- Frontend React, panel admin, `strapi/**`
- Migrasi/koreksi data historis di DB dev di luar baris uji yang dibuat sendiri oleh verifikasi

## 8. Pertanyaan terbuka (jangan ditebak)

1. **Bagaimana persisnya kamu melakukan store saat itu?** Endpoint mana yang di-hit (`POST /api/guru` lewat curl, atau lewat panel web?), payload apa yang dikirim?
2. **Nip yang kamu kirim — baru atau sudah terdaftar?** Bila sudah ada (mis. guru hasil seed), API menghitungnya `duplicates` dan memang tidak membuat baris `pengguna` — itu desain, bukan bug. Perlu diketahui bila pengamatanmu berasal dari kasus ini.
3. **Server mana yang melayani requestmu** — `php artisan serve` di checkout branch `api`, dan sudah di-restart setelah commit `85b559c` (fitur guru) ada? Server yang lama menyajikan kode lama adalah kandidat penyebab paling mungkin.
4. **Kamu mengecek baris `pengguna` di mana** — tabel DB langsung, panel UI, atau respons API? Barisnya ber-`tipe=guru`; kalau yang dicek daftar berdasarkan tipe lain, baris baru bisa terlewat dari pandangan.

## 9. Hasil diagnosis & verifikasi (tugas #4)

Dijalankan pada 2026-11-11 pada branch `api` @ `517b68d`.

### Diagnosis e2e (Tugas 1)

- Server `php artisan serve` di-restart sebelum pengujian (pid baru `55769`) → kandidat (a) tersingkir.
- Checkout server adalah branch `api` dan memuat route `POST /api/guru` → kandidat (b) tersingkir.
- `SCAN_APP_TOKEN` di `.env` **tidak valid** setelah `migrate:fresh`:
  - tanpa `Accept: application/json` → `HTTP 302` redirect ke `/login` (request tidak pernah mencapai controller);
  - dengan `Accept: application/json` → `HTTP 401 {"message":"Unauthenticated."}`.
  - Token baru diambil dari `POST /api/auth/token` dan dipakai untuk diagnosis.
- Hitungan `pengguna(tipe=guru)` sebelum/sesudah `POST /api/guru` dengan NIP baru:
  - `BEFORE=0`; respons `{"success":true,"message":"All records inserted successfully.","inserted":1,"duplicates":0,"total_received":1}`; `AFTER=1` → `delta=1`.
- Bukti pasangan shared-PK: `guru_id=174 pengguna_id=174 tipe=guru nama=Guru Uji Pengguna status=aktif jabatan=Guru Fisika`; `pengguna_guru=1 guru=1 orphan=0`.
- NIP yang sama dikirim ulang: `{"success":true,"message":"All records were duplicates; nothing inserted.","inserted":0,"duplicates":1,"total_received":1}`; jumlah `pengguna(tipe=guru)` tetap `1` → kandidat (c), sesuai desain.
- Kandidat (d) tidak terbukti: baris `pengguna(tipe=guru)` benar-benar terbentuk dan terhubung ke `guru`.

**Kesimpulan:** perilaku `POST /api/guru` sudah benar dan sudah teruji; tidak ada perubahan kode pada issue ini. Pengamatan "pengguna tidak bertambah" paling mungkin berasal dari token `.env` yang kedaluwarsa (302/401) atau NIP yang sudah terdaftar (dihitung `duplicates`). Tugas 2 dan 3 dilewati sesuai §5.

### Verifikasi (Tugas 4)

- **File berubah:** hanya `plan.md` (commit ini). `app/Http/Controllers/Api/MasterStoreController.php`, `app/Http/Requests/StoreGuruBatch.php`, `tests/Feature/Api/StoreApiTest.php`, dan `resources/docs/openapi.yaml` tidak disentuh — `git diff` untuk file-file itu kosong.
- **`php artisan test --filter=StoreApiTest`** → `24 passed (86 assertions)`, durasi 2.58s.
- **`php artisan test --filter=OpenApiDocsTest`** → `3 passed (54 assertions)`, durasi 1.65s.
- **Suite penuh (`php artisan test`)** → `130 passed (807 assertions)`, durasi 7.14s.
- **`./vendor/bin/pint --test`** pada controller + request + test → `{"tool":"pint","result":"passed"}`.

Status: diagnosis menutup issue tanpa fix; seluruh tugas atomik yang relevan selesai.
