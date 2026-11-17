# Plan: Integrasi Hasil Scan RFID dengan Jadwal Pelajaran (Fase 1 - Dynamic Schedule Matcher)

## 1. Tujuan

Membangun service pencocokan dinamis (*Dynamic Schedule Matcher Service*) untuk menghubungkan data log pemindaian RFID (`log_akses`) dengan jadwal lab aktif (`jadwal_pinjaman` dan `jadwal_ajaran`) secara *runtime* tanpa mengubah skema database, sehingga setiap aktivitas scan masuk dan keluar siswa teridentifikasi mata pelajaran (`mapel`) serta guru penanggung jawabnya pada antarmuka data absensi dan response API.

## 2. Keputusan yang dikunci

1. **Pendekatan Murni Dynamic Resolver (Tanpa Migrasi DB):** Tidak ada tabel atau kolom baru di database. Seluruh logika pencocokan dihitung secara dinamis saat data diminta (*runtime matching*) melalui service `App\Services\AttendanceScheduleMatcher`.
2. **Prioritas Pencocokan Bertingkat:**
   - Prioritas 1: `jadwal_pinjaman` (jadwal insidental/event berdasarkan kecocokan tanggal spesifik `tanggal = scan_date`).
   - Prioritas 2: `jadwal_ajaran` (jadwal reguler mingguan berdasarkan nama hari `hari = scan_day`, misalnya 'senin', 'selasa', dst.).
3. **Threshold Toleransi Waktu (Time Buffer):** Ditetapkan toleransi waktu $\pm 30$ menit dari jam pelajaran (`jam_mulai - 30 menit <= jam_scan <= jam_selesai + 30 menit`) guna mengantisipasi siswa yang melakukan scan sebelum pelajaran dimulai atau beberapa saat setelah jam pelajaran berakhir.
4. **Kriteria Validitas 3 Dimensi (Siapa, Di Mana, Kapan):**
   - Siswa harus terdaftar pada kelas yang sesuai dengan jadwal (`siswa.kelas_id == jadwal.kelas_id`).
   - Lokasi reader RFID (`log_akses.lokasi_id`) harus terhubung ke labkom (`labkom.lokasi_id`) yang menjadi rujukan ruangan jadwal (`ruang_ajaran.labkom_id == jadwal.ruang_ajaran_id`).
   - Jika kartu di-scan oleh guru atau siswa di luar jadwal kelasnya, field mata pelajaran diisi `null` / `"-"`.
5. **Pencegahan Masalah N+1 Query:** Service menyediakan pencocokan tunggal (`matchOne`) dan batch (`matchBatch`) yang melakukan eager-loading terhadap jadwal, ruangan, dan mata pelajaran pada rentang tanggal terkait.
6. **Titik Integrasi:** Informasi mata pelajaran dan guru disematkan pada response tabel web di `DataController@index` dan endpoint data API di `DataApiController@logAkses`.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| buat | `app/Services/AttendanceScheduleMatcher.php` — service utama logika pencocokan jadwal |
| ubah | `app/Http/Controllers/DataController.php` — menyematkan info mapel & jadwal pada props tabel absensi |
| ubah | `app/Http/Controllers/Api/DataApiController.php` — menyematkan info mapel/jadwal pada method `logAkses` |
| ubah | `resources/js/Pages/Data/Index.jsx` — menambahkan kolom "Mata Pelajaran" pada tabel data presensi |
| buat | `tests/Unit/Services/AttendanceScheduleMatcherTest.php` — unit test logika matcher dan edge cases |
| buat | `tests/Feature/AttendanceScheduleMatchingTest.php` — feature test verifikasi response web dan API |
| ubah | `plan.md` — checklist progres dan hasil verifikasi |

## 4. File yang TIDAK boleh diubah

- Seluruh `database/migrations/**` (aturan ketat: skema database tidak berubah).
- `composer.json` dan `package.json` (aturan ketat: dilarang menambah dependensi baru).
- `app/Models/**` (tidak mengubah skema atau konfigurasi model dasar).
- `app/Http/Controllers/AbsensiController.php` (dashboard visualisasi kalender tetap menggunakan alur yang ada).
- `app/Http/Controllers/Api/LogAksesController.php` (alur ingestion batch RFID scanner tetap ringan dan tanpa latensi).
- `routes/api.php` dan `routes/web.php` (rute endpoint yang ada dipertahankan).
- File test lain yang sudah ada sebelumnya di `tests/**`.

## 5. Tugas atomik (maksimal 6, masing-masing satu commit)

- [x] 1. **feat(service): implement AttendanceScheduleMatcher service** — buat service di `app/Services/AttendanceScheduleMatcher.php` dengan pencocokan bertingkat (pinjaman -> reguler), time buffer $\pm 30$ menit, dan relasi lokasi reader ke ruang ajaran.
  - **Hasil:** SELESAI — commit `90d7d6b`. `matchOne()`/`matchBatch()`, buffer ±30 menit, prioritas pinjaman → reguler, validasi siswa/kelas/lokasi reader, eager-loading anti N+1, resolusi `uid` lewat `v_scan_lookup`.
- [x] 2. **test(unit): add unit tests for AttendanceScheduleMatcher** — buat `tests/Unit/Services/AttendanceScheduleMatcherTest.php` mencakup skenario: waktu pas, waktu dalam buffer (sebelum/sesudah), waktu di luar buffer (null), prioritas pinjaman vs reguler, dan scan non-siswa.
  - **Hasil:** SELESAI — commit `91ffd48`. 14 test / 38 assertions.
- [x] 3. **feat(controller): integrate schedule matcher into DataController and DataApiController** — panggil matcher pada `DataController@index` dan `DataApiController@logAkses` untuk menyertakan nama mapel dan guru pada data yang dikembalikan.
  - **Hasil:** SELESAI — commit `664af9a`. Props web dan JSON API mendapat `mapel`, `guru`, `jenis_jadwal`, `jam_pelajaran` (null bila tidak cocok).
- [x] 4. **feat(ui): display mapel and schedule in Data/Index view** — tampilkan kolom "Mata Pelajaran" pada tabel absensi di `resources/js/Pages/Data/Index.jsx`.
  - **Hasil:** SELESAI — commit `e82efc7`. Kolom menampilkan mapel, guru, jam pelajaran, dan badge "Pinjaman"; diverifikasi di browser (Playwright).
- [x] 5. **test(feature): add feature integration test for matched schedule endpoints** — buat `tests/Feature/AttendanceScheduleMatchingTest.php` untuk memvalidasi props data web dan response JSON API.
  - **Hasil:** SELESAI — commit `0309c9e`. 6 test / 84 assertions (web props, JSON API, filter, non-siswa, prioritas pinjaman).
- [x] 6. **docs(plan): update progress checklist and verify codebase** — jalankan Pint, build Vite, test suite penuh, dan lengkapi checklist pada `plan.md`.
  - **Hasil:** SELESAI — commit ini; rincian di §9.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Jalankan unit test matcher jadwal
php artisan test --filter=AttendanceScheduleMatcherTest

# 2. Jalankan feature test integrasi data web & API
php artisan test --filter=AttendanceScheduleMatchingTest

# 3. Jalankan suite test penuh untuk memastikan zero regression
php artisan test

# 4. Verifikasi format kode PHP dengan Laravel Pint
./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php app/Http/Controllers/DataController.php app/Http/Controllers/Api/DataApiController.php

# 5. Verifikasi build frontend React
npm run build
```

## 7. Di luar cakupan

- Pembuatan tabel database baru, penambahan kolom FK, atau perubahan skema database (Fase 2).
- Perhitungan rekap kehadiran kumulatif dan deteksi alpa otomatis.
- Modifikasi logika penerimaan batch log dari mesin scanner RFID di `POST /api/log-akses/batch`.
- Penyimpanan status pairing masuk-keluar ke dalam sesi database terpisah.

## 8. Pertanyaan terbuka

1. Apakah nama guru pengampu perlu ditampilkan bersamaan dengan nama mata pelajaran di tabel (misal: "Pemrograman Dasar - Rina Sari, S.Kom.") atau cukup nama mapel saja?
2. Pada fitur ekspor Excel (`DataController@export`), apakah kolom mata pelajaran perlu ditambahkan ke file spreadsheet yang diunduh pada fase ini?

## 9. Hasil verifikasi (tugas #6)

Dijalankan pada 2026-11-17 pada branch `api` @ `0309c9e`.

### Ringkasan commit

| Tugas | Commit |
|---|---|
| 1. feat(service) | `90d7d6b` |
| 2. test(unit) | `91ffd48` |
| 3. feat(controller) | `664af9a` |
| 4. feat(ui) | `e82efc7` |
| 5. test(feature) | `0309c9e` |
| 6. docs(plan) | commit ini |

### Perintah verifikasi (§6)

| # | Perintah | Hasil |
|---|---|---|
| 1 | `php artisan test --filter=AttendanceScheduleMatcherTest` | 14 passed (38 assertions), 1.04s |
| 2 | `php artisan test --filter=AttendanceScheduleMatchingTest` | 6 passed (84 assertions), 1.07s |
| 3 | `php artisan test` | 150 passed (929 assertions), 3.71s |
| 4 | `./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php app/Http/Controllers/DataController.php app/Http/Controllers/Api/DataApiController.php` | `{"tool":"pint","result":"passed"}` |
| 5 | `npm run build` | sukses, `✓ built in 2.15s` → `public/build/` |

Verifikasi tambahan:
- `./vendor/bin/pint` (format seluruh repo) → `{"tool":"pint","result":"passed"}`.
- Uji UI Playwright pada `/data` (tugas #4): header "Mata Pelajaran" tampil; baris cocok menampilkan `Pemrograman Dasar - Rina Sari, S.Kom. · 08:00 - 09:00`; baris di luar jadwal menampilkan `—` → `UI_CHECK=passed`.

### Catatan cakupan

- Tidak ada perubahan `database/migrations/**`, `app/Models/**`, `routes/**`, `composer.json`, `package.json`, `AbsensiController`, maupun `LogAksesController`.
- File baru: `app/Services/AttendanceScheduleMatcher.php`, `tests/Unit/Services/AttendanceScheduleMatcherTest.php`, `tests/Feature/AttendanceScheduleMatchingTest.php`.
- File diubah: `app/Http/Controllers/DataController.php`, `app/Http/Controllers/Api/DataApiController.php`, `resources/js/Pages/Data/Index.jsx`, `plan.md`.
- Pertanyaan terbuka §8 sengaja tidak dijawab (menunggu keputusan pemilik produk); implementasi menampilkan mapel dan guru sebagai dua field terpisah sehingga kedua opsi tetap mudah diterapkan.
