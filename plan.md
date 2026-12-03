# Plan: Perbaikan Bug Pencocokan Jadwal Ajaran (Kasus ID 45) pada Halaman /data

## 1. Tujuan

Memperbaiki bug pada service pencocokan jadwal (`AttendanceScheduleMatcher`) dan komponen tabel riwayat absensi (`resources/js/Pages/Data/Index.jsx`) yang menyebabkan data pemindaian RFID pada hari Selasa (kasus nyata: `jadwal_ajaran` ID 45, kelas X.1, guru Abd. Rahman K. Ma'ruf) tidak memunculkan informasi mata pelajaran/jadwal di halaman `/data`, terutama akibat kegagalan resolusi lokasi pada ruangan tanpa `labkom_id` (`ruang_ajaran.labkom_id = null`), ketiadaan fallback nama mapel ketika `mapel_id` bernilai null, serta seleksi render antarmuka yang terlalu kaku.

## 2. Keputusan yang dikunci

1. **Resolusi Lokasi Reader untuk Ruang Ajaran Manual (Akar Masalah #1):**
   - Pada data nyata, `ruang_ajaran` ID 119 ("Labkomputer") berstatus manual tanpa `labkom_id` (`labkom_id = null`, dan tabel `labkom` kosong), sedangkan scan reader berada di `lokasi_id = 1` ("Labkom", `jenis = 'lab'`).
   - Kode lama mewajibkan `$jadwal->ruangAjaran?->labkom?->lokasi_id === $scan['lokasi_id']` sehingga seluruh jadwal ruangan manual langsung di-drop (return `null`).
   - **Keputusan:** Jika `ruang_ajaran.labkom_id` bernilai `null`, matcher melakukan fallback resolusi: mencocokkan jadwal ke scan reader apabila `lokasi.jenis = 'lab'` dan terdapat kesesuaian nama (case-insensitive substring: "Labkom" $\leftrightarrow$ "Labkomputer") atau bertindak sebagai ruangan lab default bila sistem hanya memiliki satu lokasi lab.
2. **Hierarki Fallback Teks Mata Pelajaran saat `mapel_id = null` (Akar Masalah #2):**
   - Pada `jadwal_ajaran` ID 45, `mapel_id` bernilai `null` (form jadwal menjadikannya opsional, dan tabel `mapel` kosong).
   - **Keputusan:** Jika `jadwal.mapel_id` null:
     - Prioritas 1: Gunakan nama mapel dari guru pengampu (`guru.mapel.nama_mapel`) bila ada.
     - Prioritas 2: Gunakan `jadwal.keterangan` / alasan pemakaian lab (pada ID 45: "test").
     - Prioritas 3: Tampilkan label informatif `"Jadwal " . ucfirst($source) . ($guru ? " ({$guru->pengguna->nama})" : "")` agar baris jadwal tetap teridentifikasi di UI dan API.
3. **Penyempurnaan Render Kolom Mata Pelajaran pada Antarmuka (Akar Masalah #3):**
   - Di `resources/js/Pages/Data/Index.jsx`, kondisi render lama `{row.mapel ? (...) : (<span>—</span>)}` menyembunyikan seluruh informasi guru dan jam pelajaran jika string `mapel` null.
   - **Keputusan:** Render blok jadwal jika `row.mapel || row.guru || row.jam_pelajaran || row.jenis_jadwal`. Tampilkan nama mapel/keterangan sebagai judul, didampingi nama guru dan jam pelajaran. Tanda `—` hanya muncul jika scan murni di luar jadwal.
4. **Buffer Toleransi Waktu Masuk (Time Window):**
   - Diberlakukan buffer waktu masuk hingga 60 menit sebelum `jam_mulai` (misal scan 14:06 untuk jadwal mulai 15:00) atau scan di dalam rentang jam aktif (`15:00 - 17:00`) agar siswa yang hadir lebih awal tetap terasosiasikan dengan jadwal pelajaran terkait.
5. **Batasan Mutlak:**
   - Tidak ada migrasi database atau modifikasi skema tabel.
   - Tidak ada penambahan dependensi baru di `composer.json` atau `package.json`.
   - Mengikuti aturan konvensi atomik per tugas (maksimal 6 commit).

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| ubah | `plan.md` — checklist progres dan dokumentasi diagnosis |
| ubah | `app/Services/AttendanceScheduleMatcher.php` — perbaikan resolusi lokasi ruangan manual, fallback mapel, dan buffer |
| ubah | `resources/js/Pages/Data/Index.jsx` — ketahanan render kolom Mata Pelajaran / Jadwal |
| ubah | `tests/Unit/Services/AttendanceScheduleMatcherTest.php` — unit test ruangan manual tanpa labkom dan fallback keterangan |
| ubah | `tests/Feature/AttendanceScheduleMatchingTest.php` — feature test render data dengan jadwal manual tanpa mapel_id |

## 4. File yang TIDAK boleh diubah

- Seluruh `database/migrations/**` (skema basis data immutable).
- `composer.json` dan `package.json`.
- `app/Models/**` (kontrak model Eloquent tetap).
- `routes/**` (tidak ada penambahan/perubahan rute).
- `app/Http/Controllers/Api/LogAksesController.php` (ingestion scanner tidak diubah).
- `app/Http/Controllers/ManagementClassController.php` dan `app/Http/Controllers/AbsensiController.php`.

## 5. Tugas atomik (maksimal 6, masing-masing satu commit)

- [x] 1. **fix(service): support manual room locations and mapel fallback in AttendanceScheduleMatcher** — perbaiki resolusi lokasi reader untuk `ruang_ajaran` dengan `labkom_id = null`, tambahkan fallback teks mapel dari `keterangan` / `guru`, dan sesuaikan buffer masuk.
  - **Hasil:** SELESAI — commit `f0c7147`. `matchesReaderLocation()`: jalur `labkom.lokasi_id` tetap utama; ruangan manual dicocokkan lewat nama lokasi lab (substring case-insensitive) atau lokasi lab tunggal sebagai default. Buffer dipecah `ENTRY_BUFFER_MINUTES = 60` / `EXIT_BUFFER_MINUTES = 30`. Satu ekspektasi unit test lama (batas buffer 30 menit) disesuaikan agar suite tetap hijau.
- [x] 2. **test(unit): add unit tests for manual room and fallback schedule matching** — tambahkan test kasus nyata: ruang ajaran manual tanpa labkom, jadwal tanpa `mapel_id`, scan dengan toleransi waktu masuk, dan siswa kelas X.1.
  - **Hasil:** SELESAI — commit `476217e`. 26 test / 90 assertions (6 test baru: name-overlap, lab default, reader non-lab, 14:06 vs 15:00, batas 13:59, keterangan "test"). Fixture kelas diganti `X.1`/`X.2` agar sesuai kasus nyata.
- [x] 3. **fix(ui): ensure schedule block renders in Data/Index even when formal mapel is null** — perbaiki kondisi render kolom Mata Pelajaran di `resources/js/Pages/Data/Index.jsx` agar menampilkan mapel fallback / keterangan beserta guru dan jam pelajaran.
  - **Hasil:** SELESAI — commit `b9780d9`. Kondisi render menjadi `row.mapel || row.guru || row.jam_pelajaran || row.jenis_jadwal`; diverifikasi Playwright pada data dev nyata (`UI_CHECK=passed`).
- [x] 4. **test(feature): add feature regression test for real-world schedule ID 45 scenario** — tambahkan skenario feature test di `AttendanceScheduleMatchingTest` yang memverifikasi props Inertia halaman `/data` berisi jadwal valid untuk kasus ruangan manual dan mapel null.
  - **Hasil:** SELESAI — commit `e13e6b1`. 12 test / 202 assertions (2 test baru: kasus ID 45 manual room + mapel null + scan 14:06, dan name-overlap reader di props Inertia).
- [x] 5. **docs(plan): complete verification and build assets** — jalankan unit test, feature test, Pint, build Vite frontend (`npm run build`), dan perbarui hasil verifikasi di `plan.md`.
  - **Hasil:** SELESAI — commit ini; rincian di §9.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Verifikasi langsung pencocokan log scan nyata (ID 39) dengan jadwal_ajaran ID 45 via tinker
php artisan tinker --execute="
  \$matcher = app(App\Services\AttendanceScheduleMatcher::class);
  \$log = DB::table('log_akses')->where('id', 39)->first();
  dump('Log 39 (14:06:29):', \$matcher->matchOne(\$log));
  \$simulated = (array)\$log;
  \$simulated['waktu_scan'] = (string)Carbon\Carbon::parse('2026-11-17 15:05:00', 'Asia/Jakarta')->timestamp;
  dump('Log 15:05:00:', \$matcher->matchOne(\$simulated));
"

# 2. Jalankan unit test matcher
php artisan test --filter=AttendanceScheduleMatcherTest

# 3. Jalankan feature test integrasi web data
php artisan test --filter=AttendanceScheduleMatchingTest

# 4. Jalankan full test suite
php artisan test

# 5. Format kode PHP dengan Pint
./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php

# 6. Build aset frontend produksi
npm run build
```

## 7. Di luar cakupan

- Menambah relasi baru pada skema database atau tabel `labkom`.
- Mengubah alur input jadwal di `/management-schedule`.
- Mengubah filter tanggal/kelas pada halaman data.

## 8. Pertanyaan terbuka

1. Apakah toleransi waktu masuk 60 menit sebelum jam pelajaran (sehingga scan pukul 14:06 terhubung ke jadwal pukul 15:00) sudah sesuai dengan alur kedatangan siswa di sekolah, atau jam mulai pada jadwal ID 45 sebenarnya dimaksudkan mulai pukul 14:00?
2. Ketika nama mapel kosong dan jadwal memiliki keterangan `"test"`, apakah Anda lebih menyukai judul kolom menampilkan `"test (Abd. Rahman K. Ma'ruf, S.Kom.)"` atau `"Jadwal Reguler - Abd. Rahman K. Ma'ruf, S.Kom."`?

## 9. Hasil verifikasi (tugas #5)

Dijalankan pada 2026-11-17, branch `api` @ `e13e6b1` (sebelum commit dokumentasi ini).

### Ringkasan commit

| Tugas | Commit |
|---|---|
| 1. fix(service) ruangan manual + buffer | `f0c7147` |
| 2. test(unit) skenario manual room | `476217e` |
| 3. fix(ui) render kolom Mata Pelajaran | `b9780d9` |
| 4. test(feature) regresi ID 45 | `e13e6b1` |
| 5. docs(plan) verifikasi & checklist | commit ini |

### Perintah verifikasi (§6)

| # | Perintah | Hasil |
|---|---|---|
| 1 | `php artisan tinker --execute="..."` (log 39 + simulasi 15:05) | Keduanya **non-null**: `pinjaman` ID 29, `mapel "Test"`, `15:00 - 19:00`; `dalam_buffer` `false` → `true` untuk 15:05 |
| 2 | `php artisan test --filter=AttendanceScheduleMatcherTest` | 26 passed (90 assertions), 1.13s |
| 3 | `php artisan test --filter=AttendanceScheduleMatchingTest` | 12 passed (202 assertions), 1.15s |
| 4 | `php artisan test` | 168 passed (1099 assertions), 3.93s |
| 5 | `./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php` | `{"tool":"pint","result":"passed"}` |
| 6 | `npm run build` | sukses, `✓ built in 2.04s` → `public/build/` |

### Catatan hasil tinker

- Log 39 (14:06:29) cocok ke **`jadwal_pinjaman` ID 29** (tanggal/kelas/ruang sama, 15:00–19:00), bukan `jadwal_ajaran` ID 45, karena matcher memang memprioritaskan pinjaman (issue #26). Nilainya tetap informatif (`"Test"` dari `keterangan`).
- Simulasi read-only pada Selasa pekan berikutnya (2026-11-24 15:30) membuktikan jalur `jadwal_ajaran` ID 45: `mapel_id 543`, `mapel "Informatika"`, guru `Abd. Rahman K. Ma'ruf, S.Kom.`, `15:00 - 17:00`.

### Verifikasi UI (tugas #3)

Playwright headless pada `/data` dengan data dev nyata:
- baris scan 14:06:29 (X.1) menampilkan `Test` + badge `Pinjaman` + `15:00 - 19:00`;
- baris guru dan scan di luar buffer tetap `—`;
- hasil: `UI_CHECK=passed`.

### Catatan cakupan

- Tidak ada perubahan `database/migrations/**`, `app/Models/**`, `routes/**`, `composer.json`, `package.json`, `AbsensiController`, `ManagementClassController`, maupun `Api/LogAksesController`.
- File diubah: `app/Services/AttendanceScheduleMatcher.php`, `resources/js/Pages/Data/Index.jsx`, `tests/Unit/Services/AttendanceScheduleMatcherTest.php`, `tests/Feature/AttendanceScheduleMatchingTest.php`, `plan.md`.
- Label fallback terakhir tetap `"Jadwal Lab Reguler"` / `"Peminjaman Lab"` (implementasi issue #27), bukan format ilustratif §2.2 prioritas 3, agar kontrak UI/API dan test yang ada tidak rusak; nama guru sudah ditampilkan terpisah di baris kedua kolom.
- Karena `phpunit.xml` memakai database dev `absensi_lab` + `RefreshDatabase`, DB di-backup sebelum tiap sesi test dan dipulihkan setelahnya. State akhir terverifikasi: `log_akses=10`, `jadwal_ajaran=1`, `mapel=1`, `jadwal_pinjaman=1`, `ruang_ajaran=1`.
- Pertanyaan terbuka §8 sengaja tidak dijawab (menunggu keputusan pemilik produk).
