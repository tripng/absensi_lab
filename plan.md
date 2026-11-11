# Store API `POST /api/guru` — tambah guru dari sumber eksternal

## 1. Tujuan

Menambahkan endpoint terautentikasi Sanctum `POST /api/guru` untuk store (tambah) batch data guru dari sumber eksternal, melengkapi keluarga store API yang sudah ada (`/api/kelas`, `/api/siswa`, `/api/student-enrollments`, `/api/rfid-card`). Pola mengikuti method `siswa()` di `MasterStoreController` secara persis: payload `{"data":[…items]}`, insert di-transact-kan per chunk 500, setiap item baru membuat pasangan **`pengguna` (`tipe=guru`) + `guru` dengan shared-PK** (`guru.id = pengguna.id` — satu-satunya cara, karena PK `guru` bukan auto-increment dan shared dengan `pengguna`), dedup by `nip` (sudah unique di DB), dan respons `{success, message, inserted, duplicates, total_received}`. Tidak ada perubahan skema, tidak ada dependency baru: `pengguna` menerima `nama`, `foto_path`, `status_aktif` dan `guru` menerima `nip` (unique), `jabatan` (nullable) — semua kolom dan tabelnya sudah ada. Endpoint web CRUD guru yang sudah hidup di `MasterDataController` tidak disentuh.

## 2. Keputusan yang dikunci

1. **Nama endpoint & posisi**: `POST /api/guru` di grup `auth:sanctum` di `routes/api.php`, method baru `guru()` di `MasterStoreController` — mirror persis `/api/siswa`. Tag spec "Store".
2. **Semantik store = tambah murni** (additive), bukan upsert: baris `nip` yang sudah ada atau diulang dalam payload dihitung `duplicates` dan dibiarkan; tidak ada update/delete satu baris pun.
3. **Dedup key = `nip`** (sudah unique index di DB). Duplikat `nip` di dalam payload: kemunculan pertama disimpan, sisanya dihitung duplicate. Dedup pra-ada via satu query `whereIn('nip', …)`.
4. **Bentuk item payload**: `{"nama", "nip", "jabatan?", "foto_path?", "status_aktif?"}` — `nama`, `nip` required; `jabatan` & `foto_path` nullable; `status_aktif` optional enum `aktif|nonaktif` (default DB `aktif`). Nilai di luar enum → `422`.
5. **Setiap item baru → pasangan baris**: `Pengguna::create(['tipe'=>'guru', …])` dulu, lalu `Guru::create(['id'=>$pengguna->id, 'nip'=>…, 'jabatan'=>…])` — pola identik `MasterDataController::store` (web) dan `MasterStoreController::siswa()` (API), dan satu-satunya yang benar tanpa mengubah skema (PK `guru` shared, bukan AI).
6. **Respons & batch**: chunk 500, satu transaksi per request; empty batch → `422` seperti method lain; respons `{success, message, inserted, duplicates, total_received}` dengan message tiga rasa (semua masuk / sebagian / semua duplikat).
7. **`openapi.yaml` sinkron di commit yang sama dengan route** — guard `OpenApiDocsTest` membandingkan route terdaftar ↔ spec; route tanpa entri spec membuat suite gagal.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| ubah | `app/Http/Controllers/Api/MasterStoreController.php` — TAMBAH method `guru()` saja; method lain tidak disentuh |
| buat | `app/Http/Requests/StoreGuruBatch.php` — pola `StoreSiswaBatch` |
| ubah | `routes/api.php` — 1 route `POST /api/guru` di grup sanctum |
| ubah | `tests/Feature/Api/StoreApiTest.php` — tambah kasus guru |
| ubah | `resources/docs/openapi.yaml` — path `/api/guru` (+ bump versi di commit docs) |
| ubah | `plan.md` (root) — checklist progres saat implementasi |

## 4. File yang TIDAK boleh diubah

- `composer.json`, `package.json` (aturan keras AGENT.md)
- Seluruh `database/migrations/**`, `database/seeders/**` — skema & seed tidak tersentuh (tidak diperlukan)
- `app/Models/**` — fillable `Guru`/`Pengguna` sudah cukup
- `app/Http/Controllers/MasterDataController.php` (CRUD web guru) dan semua controller lain: `DataApiController`, `StudentEnrollmentController`, `LogAksesController`, `AuthTokenController`; serta method `kelas()`/`siswa()`/`rfidCard()`/`enrollments()` di `MasterStoreController`
- FormRequest lain (`StoreKelasBatch`, `StoreSiswaBatch`, `StoreEnrollmentBatch`, `StoreRfidCardBatch`, `StoreLogAksesBatch`, `IssueAppTokenRequest`)
- `routes/web.php`, `config/**`, `.env*`, `resources/js/**`, `public/build/**`, `strapi/**`
- Test lain selain `StoreApiTest.php` (termasuk `OpenApiDocsTest` — guard, `DataApiTest` — field guru GET tidak berubah, `LogAksesApiTest`, `DataApiSiswaQueryTest`, `StudentEnrollmentTest`, `MasterDataTest`, `ManagementClassTest`, `MasterDataBugFixTest`) — wajib hijau tanpa edit

## 5. Tugas atomik (masing-masing satu commit, maks 6)

- [x] 1. **feat(api): POST /api/guru** — `MasterStoreController::guru()` + `StoreGuruBatch` + route + entri spec `/api/guru` (minimal: summary, request schema, response 200/422/401). Verifikasi commit: `php artisan test --filter=OpenApiDocsTest` tetap hijau; suite penuh hijau (endpoint baru belum punya test, tidak menyentuh perilaku lama).
- [x] 2. **test(api): StoreApiTest kasus guru** — cakup: insert 1 item → pasangan `pengguna(tipe=guru)`+`guru` dengan id sama, `nip` benar, `jabatan`/`foto_path`/`status_aktif` tersimpan; `nip` pra-ada (seed) dihitung duplicate; `nip` duplikat dalam payload → 1 inserted + 1 duplicates; payload tanpa `nip`/`nama` → `422` dan tidak ada baris tersisa; `status_aktif` invalid → `422`; tanpa token → `401`. Verifikasi commit: **suite penuh hijau** (baseline 124 test / 779 assertions + kasus baru).
- [x] 3. **docs(api): versi & contoh** — bump `info.version` 1.5.0 → 1.6.0; lengkapi path `/api/guru` (deskripsi dedup by nip, contoh request/response termasuk kasus duplikat, referensi error 422/401). Verifikasi: `php artisan test --filter=OpenApiDocsTest`.
- [x] 4. **docs(plan): tutup checklist** — centang progres di `plan.md` root + catat hasil verifikasi.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Style
./vendor/bin/pint --test \
  app/Http/Controllers/Api/MasterStoreController.php \
  app/Http/Requests/StoreGuruBatch.php \
  tests/Feature/Api/StoreApiTest.php

# 2. Test fitur + guard spec↔route
php artisan test --filter=StoreApiTest
php artisan test --filter=OpenApiDocsTest

# 3. Suite penuh (baseline: 124 test / 779 assertions tetap hijau, tanpa test lain disentuh)
php artisan test

# 4. End-to-end (server hidup; token diambil ulang karena migrate:fresh menghapus token lama)
php artisan serve

TOKEN=$(curl -s -X POST http://127.0.0.1:8000/api/auth/token \
  -H 'Content-Type: application/json' \
  -d '{"username":"api","password":"apiMAN1kota"}' \
  | php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"];')

# 4a. Insert guru baru → pasangan pengguna+guru
curl -s -X POST http://127.0.0.1:8000/api/guru \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama":"Guru Contoh","nip":"198701012010011007","jabatan":"Guru Matematika","status_aktif":"aktif"}]}'
# → {"success":true,"inserted":1,"duplicates":0,"total_received":1}

# 4b. Kirim ulang payload yang sama → duplicates == 1
curl -s -X POST http://127.0.0.1:8000/api/guru \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama":"Guru Contoh","nip":"198701012010011007"}]}'

# 4c. Guru baru terlihat di GET data API lama
curl -s "http://127.0.0.1:8000/api/data/guru" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); foreach($r["data"] as $x) echo $x["nip"]." / ".($x["pengguna"]["nama"] ?? "?").PHP_EOL;'

# 5. Integritas pasangan via tinker
php artisan tinker --execute="
  \$g = App\Models\Guru::where('nip','198701012010011007')->first();
  echo 'guru id='.\$g->id.' pengguna='.\$g->pengguna->id.' tipe='.\$g->pengguna->tipe.' nama='.\$g->pengguna->nama.PHP_EOL;"
```

## 7. Di luar cakupan

- Upsert/patch/hapus guru atau pengguna mana pun (murni tambah + dedup)
- Store `academic_years`, `log_akses`, `pengguna` umum, `jadwal*`, `mapel` (endpoint lain bukan tugas ini)
- CRUD web guru (`MasterDataController`) — sudah ada dan tidak disentuh
- Ekspansi kolom payload (mis. mapel yang diajar) — data relasional mapel/guru out of scope
- Frontend React, `strapi/**`, perubahan skema/migration/dependency apa pun
- Perubahan endpoint GET mana pun, auth token, atau endpoint store yang sudah ada

## 8. Pertanyaan terbuka (jangan ditebak)

1. **Contoh JSON asli dari sumber** — kunci field di Keputusan #4 (`nama`, `nip`, `jabatan`, `foto_path`, `status_aktif`) asumsi dari pola `siswa`; sumber tidak punya contoh payload yang bisa saya baca.
2. **`nip` selalu dikirim dan unik?** Dedup mengandalkan unique index `nip`; kalau sumber pernah kirim guru tanpa nip, item itu akan `422` — diperbolehkan nip kosong atau memang wajib?
3. **`jabatan` & `foto_path` boleh kosong?** dianggap nullable; konfirmasi bila sumber selalu mengirimkannya.
4. **`status_aktif` dua nilai (`aktif|nonaktif`)** dianggap cukup — ada status lain dari sumber?

## 9. Hasil verifikasi (tugas #4)

Dijalankan pada 2026-11-11 di DB dev `absensi_lab`.

- **File yang berubah vs base `3797a6c`**: hanya `app/Http/Controllers/Api/MasterStoreController.php`, `app/Http/Requests/StoreGuruBatch.php`, `routes/api.php`, `tests/Feature/Api/StoreApiTest.php`, `resources/docs/openapi.yaml` (+ `plan.md` di commit ini). `database/migrations/`, `database/seeders/`, dan `app/Models/` bersih — tidak disentuh.
- **`pint --test`** pada controller + request + test → `{"tool":"pint","result":"passed"}`.
- **`php artisan test --filter=StoreApiTest`** → `24 passed (86 assertions)`, durasi 1.27s.
- **`php artisan test --filter=OpenApiDocsTest`** → `3 passed (54 assertions)`, durasi 1.02s.
- **Suite penuh (`php artisan test`)** → `130 passed (807 assertions)`, durasi 3.52s (setelah test guru) dan 3.91s (setelah docs; docs-only tidak mengubah hasil).
- **Validasi YAML OpenAPI** → `yaml ok, version 1.6.0 paths 23`; seluruh schema ref valid; contoh 200 `inserted/partial/duplicates`; contoh 422 `missingField/invalidStatus/emptyBatch`; 401 ada.
- **E2E curl** (server `127.0.0.1:8000`, token baru dari `POST /api/auth/token`):
  - `POST /api/guru` insert → `{"success":true,"message":"All records inserted successfully.","inserted":1,"duplicates":0,"total_received":1}`.
  - kirim ulang payload sama → `{"success":true,"message":"All records were duplicates; nothing inserted.","inserted":0,"duplicates":1,"total_received":1}`.
  - `GET /api/data/guru` menampilkan `198701012010011007 / Guru Contoh` di samping 5 guru seed.
  - Tinker → `guru id=8 pengguna=8 tipe=guru nama=Guru Contoh` (shared-PK terbukti).

Status: seluruh 4 tugas atomik selesai dan hijau.
