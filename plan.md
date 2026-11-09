# API Store — siswa, kelas, student_enrollments

## 1. Tujuan

Menyediakan tiga endpoint API terautentikasi Sanctum untuk **store** (tulis/tambah) data dari sumber eksternal pada tiga tabel: `POST /api/kelas`, `POST /api/siswa`, dan `POST /api/student-enrollments`. Pola mengikuti endpoint ingest yang sudah ada (`LogAksesController::storeBatch` + `StoreLogAksesBatch`): payload berupa daftar item, insert di-transact-kan, dedup dicatat, dan respons memberi hitungan `{inserted, duplicates, total_received}`. Tidak ada dependency baru dan tidak ada perubahan skema — ketiga tabel beserta `pengguna` (pasangan shared-PK `siswa`) dan `academic_years` (FK enrollment) sudah ada.

## 2. Keputusan yang dikunci

1. **Nama endpoint**: pakai nama yang sudah dipakai GET API (`/api/kelas`, `/api/siswa`, `/api/student-enrollments`) — bukan `classes`/`students` — supaya konsisten dengan `routes/api.php` yang ada.
2. **Semantik store = tambah (additive), tidak menghapus apa pun.** Versi draft tugas punya klausul "hapus dulu datanya"; tugas final ini tidak lagi. Endpoint baru TIDAK men-delete/truncate satu baris pun.
3. **Idempotensi & dedup per tabel:**
   - `kelas`: tabel tidak punya unique index pada `nama_kelas` → dedup level aplikasi (`firstOrCreate` by `nama_kelas`, termasuk duplikat di dalam payload). Item baru `{nama_kelas, tingkat?, tahun_ajaran?}`.
   - `siswa`: PK shared dengan `pengguna` → per item dibuat `pengguna(tipe=siswa)` (auto-increment id) lalu `siswa` dengan id sama, satu baris pasangan per transaksi. Dedup by `nisn` (sudah unik di DB): item yang NISN-nya sudah ada dihitung duplicate, tidak error; duplikat NISN di dalam payload → disimpan pakai kemunculan pertama, sisanya dihitung duplicate. Item: `{nama, nisn, tahun_masuk, kelas?, foto_path?, status_aktif?}` — `kelas` = string `nama_kelas`, dicocokkan via lookup, tidak cocok → `kelas_id` null.
   - `student_enrollments`: terima ID langsung `{student_id, class_id, academic_year_id, status?}` karena ketiganya terekspos via GET `/api/data/*`. Unique `(student_id, academic_year_id)` di DB + FK exists-check validasi → tidak cocok = `422`. `status` `Rule::in(StudentEnrollmentController::STATUSES)` (active/prompted/... lihat controller), default `'active'`.
4. **All-or-nothing validasi, tapi duplicate pra-ada ≠ error.** Item gagal validasi `422` seluruh request (pola `StoreLogAksesBatch`); baris yang sudah ada disiplin dalam payload/DB hanya dihitung `duplicates` — menyamai respons `LogAksesController::storeBatch` `{inserted, duplicates, total_received}`.
5. **Chunking**: insert per maksimal 500 baris per batch di dalam satu transaksi per request.
6. **openapi.yaml sinkron di commit yang sama dengan routenya** — guard test `OpenApiDocsTest` membandingkan route terdaftar ↔ spec; route tanpa entri spec membuat `php artisan test` gagal.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| buat | `app/Http/Controllers/Api/MasterStoreController.php` — 3 method: `kelas()`, `siswa()`, `enrollments()` |
| buat | `app/Http/Requests/StoreKelasBatch.php`, `StoreSiswaBatch.php`, `StoreEnrollmentBatch.php` — pola `StoreLogAksesBatch` |
| ubah | `routes/api.php` — 3 route `POST` di grup `auth:sanctum` |
| buat | `tests/Feature/Api/StoreApiTest.php` — Pest feature test |
| ubah | `resources/docs/openapi.yaml` — 3 path baru + contoh |
| ubah | `plan.md` (root) — checklist progres saat implementasi |

## 4. File yang TIDAK boleh diubah

- `composer.json`, `package.json` (aturan keras `AGENT.md`)
- Seluruh `database/migrations/**`, `database/seeders/**`
- `app/Models/**` — fillable model yang ada sudah cukup
- Controller/test/janji yang sudah ada: `LogAksesController`, `DataApiController`, `StudentEnrollmentController`, `OpenApiDocsTest`, dst.
- `resources/js/**`, `config/**`, `.env`, `.env.example`, `strapi/**`, `public/build/**`
- Tidak ada penghapusan data di mana pun melalui endpoint baru ini

## 5. Tugas atomik (masing-masing satu commit, maks 6)

- [x] 1. **feat(api): POST /api/kelas** — method + `StoreKelasBatch` + route + entri spec `/api/kelas` di `openapi.yaml` (guard tetap hijau).
- [x] 2. **feat(api): POST /api/siswa** — method + `StoreSiswaBatch` (buat `pengguna`→`siswa` shared-PK per item, dedup nisn, lookup `kelas` by nama) + route + entri spec.
- [x] 3. **feat(api): POST /api/student-enrollments** — method + `StoreEnrollmentBatch` (exists-check tiga FK, `Rule::in` status, dedup unique pasangan) + route + entri spec.
- [x] 4. **test(api): StoreApiTest** — cakup per tabel: sukses insert; item duplikat (payload & pra-ada) dihitung duplicate; `422` payload invalid / FK tak ada / status di luar daftar; `401` tanpa token; siswa baru menghasilkan pasangan `pengguna`+`siswa` dengan id sama; `kelas_id` null bila `kelas` tidak cocok.
- [x] 5. **docs(api): lengkap & version** — bump `info.version` → 1.2.0, tag baru ("Store"), contoh request/response ketiga endpoint.
- [x] 6. **docs(plan): tutup checklist** — centang progres di `plan.md` root + catatan hasil verifikasi.

## 6. Tugas verifikasi (perintah persis)

```bash
# 1. Style
./vendor/bin/pint --test app/Http/Controllers/Api/MasterStoreController.php \
  app/Http/Requests/Store*.php tests/Feature/Api/StoreApiTest.php

# 2. Test fitur baru + guard spec↔route
php artisan test --filter=StoreApiTest
php artisan test --filter=OpenApiDocsTest

# 3. Suite penuh (baseline: 51 test / 261 assertions tetap hijau)
php artisan test

# 4. End-to-end manual
php artisan serve
php artisan api:token store-master --save-to-env=MASTER_STORE_TOKEN
TOKEN=$(grep '^MASTER_STORE_TOKEN=' .env | cut -d= -f2)

# 4a. kelas — panggil 2× dengan isi sama → duplicates == 1 pada panggilan kedua
curl -s -X POST http://127.0.0.1:8000/api/kelas \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama_kelas":"XI.PPL","tingkat":"XI","tahun_ajaran":"2026/2027"}]}'

# 4b. siswa — verifikasi pasangan pengguna+siswa bisa dibaca via GET lama
curl -s -X POST http://127.0.0.1:8000/api/siswa \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"nama":"Budi Contoh","nisn":"0051234567","tahun_masuk":2026,"kelas":"XI.PPL"}]}'
mysql -u absensi -p absensi_lab -e "SELECT p.id, p.tipe, p.nama, s.nisn FROM pengguna p JOIN siswa s ON s.id = p.id WHERE s.nisn='0051234567';"

# 4c. student-enrollments — pakai id hasil 4a/4b + id academic_years existing
curl -s -X POST http://127.0.0.1:8000/api/student-enrollments \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"data":[{"student_id":<id-siswa>,"class_id":<id-kelas>,"academic_year_id":<id-tahun>,"status":"active"}]}'

# 5. Hitung akhir via tinker
php artisan tinker --execute="echo App\Models\Kelas::count().' kelas / '.App\Models\Siswa::count().' siswa / '.App\Models\StudentEnrollment::count().' enrollment';"
```

## 7. Di luar cakupan

- Penghapusan/wipe data apa pun (verifikasi dulu bila "hapus dulu" ternyata masih diminta)
- Store `pengguna` umum, `guru`, `academic_years`, `rfid_card`, `log_akses`, jadwal*
- Modifikasi/patch data existing (murni tambah + dedup, bukan upsert)
- Frontend React, `strapi/**`, upload foto, role/permission
- Perubahan skema, migration, dependency, atau endpoint GET existing

## 8. Pertanyaan terbuka (jangan ditebak)

1. Format payload dari API sumber: apakah daftar field di Keputusan #3 cocok? Perlu contoh JSON asli.
2. Konfirmasi: tugas final tanpa "hapus dulu datanya" — store murni additive, benar?
3. `student_enrollments`: sumber akan kirim ID langsung, atau kunci ramah manusia (nisn, nama_kelas, nama tahun)? Jika kunci namanya, perlu lookup yang berbeda dari keputusan #3.
4. `academic_years` siapa yang mengisi — sumber eksternal tidak punya endpoint untuknya; agar enrollment tak macet butuh kepastian data tahun ajaran sudah pasti terisi seed/manual.
5. Volume per batch dari sumber (chunk 500 dianggap cukup tanpa data nyata)?
6. `siswa.tahun_masuk` heks 4 digit?

## 9. Catatan hasil verifikasi

Status: **selesai** (2026-11-09).

Commit:

- `9f4f453` — feat(api): POST /api/kelas
- `5590ea4` — feat(api): POST /api/siswa
- `1708015` — feat(api): POST /api/student-enrollments
- `12c7364` — test(api): StoreApiTest
- `bb60544` — docs(api): complete Store docs and bump version to 1.2.0

Verifikasi:

- `./vendor/bin/pint --test app/Http/Controllers/Api/MasterStoreController.php app/Http/Requests/Store*.php tests/Feature/Api/StoreApiTest.php` → `passed`.
- `php artisan test --filter=StoreApiTest` → **13 passed (43 assertions)**.
- `php artisan test --filter=OpenApiDocsTest` → **3 passed (48 assertions)**.
- `php artisan test` → **106 passed (689 assertions)**.
- Uji e2e manual: tanpa token → `401`; insert kelas/siswa/enrollment → `200` dengan hitungan `inserted`/`duplicates`; item duplikat dihitung `duplicates`; status di luar daftar dan FK tidak ada → `422`. Data uji dibersihkan setelah verifikasi.
- `resources/docs/openapi.yaml`: versi `1.2.0`, tag `Store`, contoh request dan response ketiga endpoint; sinkron dengan route terdaftar.
- Tidak ada dependency baru, perubahan skema/migration, atau operasi hapus data.
- Suite test memakai database MySQL yang sama, sehingga test dijalankan berurutan (bukan paralel).

