# Pagination & filter (nisn) GET /api/data/siswa

## 1. Tujuan

Menambahkan pagination sungguhan dan filter pada `GET /api/data/siswa` di `DataApiController`, yang hari ini cuma mengembalikan maksimal 500 baris pertama (orderBy `id`) tanpa `meta` — data di atas 500 terpotong diam-diam. Pola mengikuti endpoint yang sudah punya pagination, `GET /api/data/log-akses`: parameter `page` + `per_page` (dengan clamp) dan respons `{data, meta:{current_page, per_page, total, last_page, from, to}}`. Satu-satunya filter yang disediakan adalah `nisn` (exact). Endpoint lain (13 endpoint master + `v-scan-lookup`) tidak disentuh.

## 2. Keputusan yang dikunci

1. **Selalu paginated, tanpa breaking change.** `siswa()` beralih dari `limit(500)->get()` ke `paginate()`. Respons tetap mempunyai key `data` sehingga konsumen yang hanya membaca `data` tidak rusak; `meta` ikut muncul dan isinya mempertahankan perilaku lama.
2. **Default `per_page = 500`.** Halaman 1 default memuat persis 500 baris pertama ordered by `id` — identik dengan isi respons saat ini. Clamp: `per_page` minimum 1 maksimum 500 (`MAX_PER_PAGE`); `page` minimum 1; nilai invalid/kosong → default (pola `logAkses()`).
3. **Filter hanya `nisn`, exact saja** (diputus user): satu parameter `nisn`, exact match pada `siswa.nisn` (kolom unik). Filter lain (`kelas_id`, `nama`, `status_aktif`) TIDAK dibuat di fase ini.
4. **`meta.total` selalu dikirim**, termasuk saat tanpa parameter — sumber eksternal bisa mendeteksi data terpotong vs. betul-betul habis.
5. **openapi.yaml ikut diperbarui di commit yang sama dengan kodenya** — guard `OpenApiDocsTest` memaksa sinkronisasi; parameter `page`, `per_page`, `nisn` didokumentasikan di path `/api/data/siswa`.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| ubah | `app/Http/Controllers/Api/DataApiController.php` — method `siswa()` saja |
| buat | `tests/Feature/Api/DataApiSiswaQueryTest.php` — Pest feature test pagination & filter `nisn` |
| ubah | `resources/docs/openapi.yaml` — parameter query & contoh respons paginated di `/api/data/siswa` |
| ubah | `plan.md` (root) — checklist progres saat implementasi |

## 4. File yang TIDAK boleh diubah

- `composer.json`, `package.json` (aturan keras `AGENT.md`)
- `database/migrations/**`, `database/seeders/**`, `app/Models/**`
- Method controller lain — 13 endpoint master + `vScanLookup` + `logAkses` TIDAK diubah
- `routes/api.php` — rute tidak berubah (tetap GET `/api/data/siswa`)
- Test yang sudah ada (`DataApiTest.php`, `OpenApiDocsTest.php`, dst.) — perilaku default dipertahankan sehingga test existing harus tetap hijau tanpa edit
- `resources/js/**`, `.env*`, `config/**`, `strapi/**`, `public/build/**`

## 5. Tugas atomik (masing-masing satu commit, maks 6)

[x] 1. **feat(api): pagination /api/data/siswa** — `siswa()` beralih ke `paginate()`: `page`/`per_page` dengan clamp (default 500, maks 500), respons `{data, meta}` + parameter didokumentasikan di openapi.yaml. Hijau langsung di guard & test existing (bentuk data lama tetap ada).
[x] 2. **feat(api): filter nisn /api/data/siswa** — parameter `nisn` exact match + dokumentasi parameter di openapi.yaml.
[x] 3. **test(api): DataApiSiswaQueryTest** — cakup: default tanpa param → `data` = 500 pertama ordered `id` + `meta.total` benar; `page=2` & `per_page` kecil → offset benar; `per_page > 500` → clamp ke 500; `per_page` invalid → default; `nisn` cocok → 1 baris; `nisn` tidak ada → `data` [] dengan `meta.total=0`; kombinasi `nisn` + `page`.
[x] 4. **docs(api): versi & contoh** — naikkan `info.version` satu minor dari isi file saat itu; contoh respons paginated `/api/data/siswa`.
[x] 5. **docs(plan): tutup checklist** — centang progres di `plan.md` root + catat hasil verifikasi.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Style
./vendor/bin/pint --test app/Http/Controllers/Api/DataApiController.php \
  tests/Feature/Api/DataApiSiswaQueryTest.php

# 2. Test fitur + regresi + guard
php artisan test --filter=DataApiSiswaQueryTest
php artisan test --filter=DataApiTest          # konsumen lama tetap hijau, tanpa edit file test
php artisan test --filter=OpenApiDocsTest

# 3. Suite penuh (baseline: 51 test / 261 assertions tetap hijau)
php artisan test

# 4. End-to-end
TOKEN=$(grep '^SCAN_APP_TOKEN=' .env | cut -d= -f2 | tr -d '"')
php artisan serve

# 4a. Default → data ≤ 500 + meta.total muncul
curl -s "http://127.0.0.1:8000/api/data/siswa" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo count($r["data"])." baris, total=".$r["meta"]["total"]."\n";'

# 4b. Pagination eksplisit → halaman 2 per_page 10
curl -s "http://127.0.0.1:8000/api/data/siswa?page=2&per_page=10" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo "page=".$r["meta"]["current_page"]." of ".$r["meta"]["last_page"]."\n";'

# 4c. per_page > 500 → clamp ke 500
curl -s "http://127.0.0.1:8000/api/data/siswa?per_page=9999" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo "per_page=".$r["meta"]["per_page"]."\n";'

# 4d. Filter nisn exact → 1 baris; nisn tak ada → [] dengan total=0
curl -s "http://127.0.0.1:8000/api/data/siswa?nisn=<nisn-nyata>" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo "ditemukan=".count($r["data"]).", total=".$r["meta"]["total"]."\n";'
curl -s "http://127.0.0.1:8000/api/data/siswa?nisn=0000000000" -H "Authorization: Bearer $TOKEN" \
  | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo "ditemukan=".count($r["data"]).", total=".$r["meta"]["total"]."\n";'
```

## 7. Di luar cakupan

- Filter lain (`kelas_id`, `nama`, `nama_kelas`, `status_aktif`, `tahun_masuk`) — bisa jadi tugas lanjutan bila dibutuhkan
- Pagination/filter endpoint lain (13 master + `v-scan-lookup`; `log-akses` sudah punya)
- Cursor-based pagination / `has_more` flag
- Full-text search atau index tambahan di DB
- Endpoint store dari plan sebelumnya (`/api/kelas`, `/api/siswa`, `/api/student-enrollments`, `/api/auth/token`) — plan terpisah
- Frontend React, `strapi/**`, perubahan skema, migration, dependency apa pun

## 8. Pertanyaan terbuka (jangan ditebak)

1. Nilai `nisn` dicocokkan exact string (termasuk leading zero) — sumber eksternal mengirim nisn dengan format sama persis dengan yang tersimpan? (dianggap ya; perlu contoh data nyata untuk uji)
2. `per_page=500` default dipilih demi kompatibilitas konsumen lama — tidak ada keberatan default lain?

## 9. Catatan hasil verifikasi

Status: selesai (2026-11-10).

Commit:
- ccf66e0 — feat(api): pagination /api/data/siswa
- fe774d1 — feat(api): filter nisn /api/data/siswa
- 8f92c7a — test(api): DataApiSiswaQueryTest
- 49fec63 — docs(api): bump spec version and paginated siswa example
- commit ini — docs(plan): tutup checklist pagination & filter siswa

Verifikasi:
- ./vendor/bin/pint --test app/Http/Controllers/Api/DataApiController.php tests/Feature/Api/DataApiSiswaQueryTest.php → passed.
- php artisan test --filter=DataApiSiswaQueryTest → 7 passed (41 assertions).
- php artisan test --filter=DataApiTest → 18 passed (130 assertions), file test lama tidak diubah.
- php artisan test --filter=OpenApiDocsTest → 3 passed (50 assertions).
- php artisan test → 119 passed (759 assertions).
- OpenAPI: info.version 1.3.0, parameter `nisn`/`page`/`per_page`, schema `SiswaEnvelope`, contoh respons paginated 2 baris dengan meta total 3 / last_page 2.
- E2E memakai token dari `POST /api/auth/token` (kredensial `APP_API_USERNAME`/`APP_API_PASSWORD` di `.env`), bukan `SCAN_APP_TOKEN` yang tidak ada di `.env` mesin ini. Hasil: default 2 baris total 2 per_page 500; `page=2&per_page=10` → current_page 2, 0 baris; `per_page=9999` → 500; `per_page=abc` → 500; `nisn=0061234567` → 1 baris total 1; `nisn=0000000000` → 0 baris total 0 dengan from/to null.
- Tidak ada perubahan routes, migrations, seeders, models, config, dependency, frontend, atau test existing.
