# Plan: Perbaikan Tampilan Mata Pelajaran pada Halaman Data Absensi (/data)

## 1. Tujuan

Mendiagnosis dan memperbaiki penyebab belum munculnya data mata pelajaran pada tabel riwayat absensi (`http://127.0.0.1:8000/data`), serta memastikan setiap baris pemindaian RFID yang memiliki jadwal aktif (baik yang memiliki `mapel_id` eksplisit maupun implisit melalui pengampu/keterangan jadwal) menampilkan nama mata pelajaran, guru, dan jam pelajaran secara informatif di antarmuka web dan response API tanpa mengubah skema database.

## 2. Keputusan yang dikunci

1. **Diagnosis-Pertama (Reproduksi e2e):** Memeriksa data nyata di database dev untuk menentukan akar penyebab tidak munculnya mata pelajaran di `/data`:
   - (a) Jadwal cocok tetapi kolom `mapel_id` di `jadwal_ajaran`/`jadwal_pinjaman` bernilai `null` (karena pada form jadwal, input mata pelajaran bersifat opsional);
   - (b) UI (`Index.jsx`) mengondisikan tampilan secara kaku `{row.mapel ? ... : '—'}` sehingga jadwal yang cocok tanpa mapel formal tersembunyi total;
   - (c) Scan terjadi pada `lokasi_id` yang tidak terhubung dengan `labkom.lokasi_id` ruangan jadwal (mis. reader gerbang vs reader lab);
   - (d) Belum ada jadwal yang cocok dengan waktu (hari/tanggal & jam) atau kelas siswa pada data scan dev;
   - (e) Siswa pada log scan belum memiliki `kelas_id` aktif di `v_scan_lookup`.
2. **Hierarki Resolusi Nama Mata Pelajaran (Fallback Cerdas):**
   - Prioritas 1: Bila `jadwal.mapel_id` terisi $\rightarrow$ gunakan nama mapel formal (`mapel.nama_mapel`).
   - Prioritas 2: Bila `mapel_id` null namun ada `guru_id` yang mengampu mapel $\rightarrow$ gunakan nama mapel pertama milik guru tersebut.
   - Prioritas 3: Bila tidak ada mapel guru namun ada `jadwal.keterangan` (tujuan/alasan pemakaian lab) $\rightarrow$ gunakan teks keterangan (mis. "Praktikum Jaringan").
   - Prioritas 4: Bila seluruhnya kosong $\rightarrow$ beri label sumber jadwal informatif (mis. "Jadwal Lab Reguler" atau "Peminjaman Lab"), bukan tanda strip `—`.
3. **Ketahanan Render Antarmuka (`resources/js/Pages/Data/Index.jsx`):**
   - Kolom Mata Pelajaran diperbarui agar menampilkan blok jadwal selama terdapat informasi jadwal (`row.mapel || row.guru || row.jenis_jadwal`). Tanda `—` hanya ditampilkan jika scan memang murni tidak memiliki jadwal yang cocok.
4. **Tanpa Perubahan Skema & Tanpa Dependensi:**
   - Tidak ada migrasi database baru (`database/migrations/**` tidak disentuh).
   - `composer.json` dan `package.json` tidak diubah.
5. **Standar Kode & Atomik Commit:**
   - Setiap tugas diselesaikan dengan satu commit conventional commit (`fix(...)`, `feat(...)`, `test(...)`).
   - Menjalankan `./vendor/bin/pint` dan `npm run build` sebelum penutupan.

## 3. File yang boleh diubah / dibuat

| Aksi | File |
|---|---|
| ubah | `plan.md` (root) — checklist progres dan catatan diagnosis |
| kondisional | `app/Services/AttendanceScheduleMatcher.php` — fallback mapel guru/keterangan & penanganan mapel null |
| kondisional | `resources/js/Pages/Data/Index.jsx` — ketahanan render kolom Mata Pelajaran / Jadwal |
| kondisional | `app/Http/Controllers/DataController.php` — penyesuaian mapping props tabel data jika diperlukan |
| kondisional | `tests/Unit/Services/AttendanceScheduleMatcherTest.php` — unit test fallback mata pelajaran |
| kondisional | `tests/Feature/AttendanceScheduleMatchingTest.php` — feature test render data dengan fallback jadwal |

## 4. File yang TIDAK boleh diubah

- Seluruh `database/migrations/**` (aturan ketat skema DB immutable).
- `composer.json` dan `package.json` (dilarang menambah dependensi baru).
- `app/Models/**` (kontrak model tidak diubah).
- `routes/web.php` dan `routes/api.php` (rute existing tetap dipertahankan).
- `app/Http/Controllers/AbsensiController.php` dan `app/Http/Controllers/ManagementClassController.php`.
- `app/Http/Controllers/Api/LogAksesController.php`.
- Seluruh file test existing lainnya di `tests/**`.

## 5. Tugas atomik (maksimal 6, masing-masing satu commit)

- [x] 1. **docs(plan): diagnosis akar masalah data scan vs jadwal** — jalankan skrip diagnosis untuk menguji `matchBatch()` pada baris `log_akses` dev nyata dan catat temuan di `plan.md`.
  - **Hasil:** SELESAI — commit `0adae49`; rincian temuan di §9. `matchBatch()` mengembalikan `null` untuk 5 baris terakhir; penyebab dominan: `labkom` kosong sehingga `ruang_ajaran.labkom_id` NULL, scan di luar buffer waktu, dan `mapel_id` NULL dengan tabel `mapel` kosong.
- [x] 2. **feat(service): implement mapel fallback for schedules without explicit mapel_id** — perbarui `AttendanceScheduleMatcher` untuk fallback ke mapel yang diampu guru PJ atau keterangan pemakaian lab saat `mapel_id` null.
  - **Hasil:** SELESAI — commit `09d82c8`. `resolveMapelName()`: mapel formal → mapel pertama guru PJ → `keterangan` → label `Jadwal Lab Reguler`/`Peminjaman Lab`; eager-load `guru.mapel`.
- [x] 3. **test(unit): add unit tests for schedule mapel fallbacks** — tambahkan test di `AttendanceScheduleMatcherTest` untuk memverifikasi fallback mapel guru, fallback keterangan, dan skenario mapel null.
  - **Hasil:** SELESAI — commit `6bd01bf`. 20 test / 67 assertions (6 test fallback baru).
- [x] 4. **feat(ui): improve Mata Pelajaran column rendering in Data view** — perbarui `resources/js/Pages/Data/Index.jsx` agar menampilkan detail jadwal secara tangguh bahkan jika nama mapel formal tidak terdefinisi.
  - **Hasil:** SELESAI — commit `623baba`. Helper `renderScheduleCell()` menampilkan blok bila `mapel || guru || jenis_jadwal`; `—` hanya untuk scan tanpa jadwal; diverifikasi Playwright.
- [x] 5. **test(feature): add feature regression tests for web attendance data** — perbarui `AttendanceScheduleMatchingTest` untuk memastikan response props Inertia menyajikan data jadwal lengkap ke halaman web.
  - **Hasil:** SELESAI — commit `399ee6d`. 10 test / 158 assertions (4 test fallback web props baru).
- [x] 6. **docs(plan): verify build and finalize checklist** — jalankan full test suite, Pint, build frontend (`npm run build`), dan tutup checklist di `plan.md`.
  - **Hasil:** SELESAI — commit ini; rincian di §10.

## 6. Tugas verifikasi (perintah persisnya)

```bash
# 1. Diagnosis data scan vs jadwal via tinker
php artisan tinker --execute="
  \$logs = DB::table('log_akses')->orderByDesc('id')->limit(5)->get();
  dump('Total log:', \$logs->count());
  \$matcher = app(App\Services\AttendanceScheduleMatcher::class);
  dump('Matches:', \$matcher->matchBatch(\$logs));
"

# 2. Jalankan unit test matcher
php artisan test --filter=AttendanceScheduleMatcherTest

# 3. Jalankan feature test integrasi web & API
php artisan test --filter=AttendanceScheduleMatchingTest

# 4. Jalankan full test suite untuk mencegah regresi
php artisan test

# 5. Cek format PHP dengan Laravel Pint
./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php app/Http/Controllers/DataController.php

# 6. Verifikasi build frontend React
npm run build
```

## 7. Di luar cakupan

- Penambahan form input baru atau perubahan validasi di `/management-schedule`.
- Pembuatan tabel database baru atau migrasi baru.
- Perubahan filter dropdown pencarian kelas/tanggal pada halaman Data.

## 8. Pertanyaan terbuka

1. Apakah jadwal yang ada di database lokal Anda saat ini sudah mencantumkan waktu (hari/tanggal & jam) serta kelas yang bersesuaian dengan data scan yang ada di `log_akses`?
2. Jika sebuah jadwal diinput tanpa memilih mata pelajaran (karena bersifat opsional di UI), apakah Anda lebih menyukai kolom mata pelajaran menampilkan nama mapel yang diampu guru penanggung jawab, atau teks keterangan/tujuan lab (misal: "Praktikum Jaringan")?

## 9. Catatan diagnosis (tugas #1)

Dijalankan **read-only** pada 2026-11-17 terhadap database dev `absensi_lab` (tanpa INSERT/UPDATE/DELETE, tanpa `migrate:fresh`).

### Perintah diagnosis

```bash
php artisan tinker --execute="
  \$logs = DB::table('log_akses')->orderByDesc('id')->limit(5)->get();
  dump('Total log:', \$logs->count());
  \$matcher = app(App\Services\AttendanceScheduleMatcher::class);
  dump('Matches:', \$matcher->matchBatch(\$logs));
"
```

Output:

```
"Total log:"
5
"Matches:"
array:5 [
  0 => null
  2 => null
  1 => null
  3 => null
  4 => null
]
```

### Data nyata saat diagnosis

- `log_akses`: 6 baris, seluruhnya `lokasi_id = 1` ("Labkom", jenis `lab`).
- Scan terakhir (id 28–33): **Selasa 2026-11-17 pukul 13:21:42–13:33:12**.
- `v_scan_lookup`: `0002612308` → tipe `siswa`, `kelas_id 1619` (X.1); `0006477330` → tipe `guru`.
- `jadwal_ajaran`: hanya 1 baris (id 45) — `hari selasa`, `14:30:00–17:00:00`, `kelas_id 1619`, `guru_id 1820`, `mapel_id NULL`, `keterangan "Jadwal"`, `ruang_ajaran_id 119`.
- `jadwal_pinjaman`: 0 baris.
- `mapel`: 0 baris; guru 1820 juga tidak punya mapel.
- `labkom`: 0 baris → `ruang_ajaran` 119 memiliki `labkom_id NULL` (satu-satunya ruangan).

### Uji per dimensi pencocokan

| Dimensi | Syarat matcher | Data dev | Status |
|---|---|---|---|
| Siapa (tipe) | `tipe = siswa` | 3 dari 6 scan adalah guru → ineligible (wajar); 3 scan siswa lolos tahap identitas | ✅ untuk baris siswa |
| Kelas | `siswa.kelas_id = jadwal.kelas_id` | 1619 = 1619 | ✅ |
| Kapan | `jam_mulai-30 <= scan <= jam_selesai+30` → 14:00–17:30 | scan 13:21–13:33, yaitu 27–69 menit sebelum 14:00 | ❌ semua di luar buffer |
| Di mana | `ruang_ajaran.labkom.lokasi_id = log_akses.lokasi_id` | `labkom` kosong → `ruang_ajaran.labkom_id NULL`, lokasi tak dapat diresolusi | ❌ selalu gagal |
| Mapel | `jadwal.mapel_id` → `mapel.nama_mapel` | `mapel_id NULL` dan tabel `mapel` kosong | ❌ tidak ada mapel formal |

Simulasi ulang memakai scan siswa X.1 pada jam yang berada **di dalam** jadwal (14:40 dan 15:00, `lokasi_id 1`) tetap menghasilkan `null`. Ini membuktikan kegagalan bukan hanya soal waktu: relasi lokasi ruangan tidak terbentuk sehingga `bestCandidate()` menolak pada pengecekan `ruangAjaran?->labkom?->lokasi_id`.

### Kesimpulan akar masalah (hipotesis §2.1)

- **(a) berlaku** — jadwal aktif memakai `mapel_id NULL`; seluruh tabel `mapel` kosong, jadi tidak ada nama mapel formal yang bisa ditampilkan.
- **(b) berlaku** — `Index.jsx` memakai kondisi kaku `{row.mapel ? ... : '—'}`, sehingga informasi guru/jam/keterangan ikut tersembunyi saat `mapel` null.
- **(c) berlaku** — tabel `labkom` kosong sehingga `ruang_ajaran` 119 tidak punya `labkom_id`; matcher tidak pernah bisa mencocokkan lokasi reader. Ini penyebab dominan `matchBatch()` = `null`.
- **(d) berlaku** — jadwal 14:30–17:00 sedangkan scan 13:21–13:33, di luar buffer ±30 menit.
- **(e) tidak berlaku** — siswa pada log sudah memiliki `kelas_id` aktif dan cocok dengan jadwal.

Jadi penyebab tidak munculnya mata pelajaran **bukan satu bug tunggal**: tidak ada scan yang cocok jadwal (c + d), dan kalaupun cocok tidak ada data mapel (a) serta UI menyembunyikan seluruh blok jadwal (b).

### Implikasi untuk tugas berikutnya

- Tugas #2 tetap perlu mengimplementasikan fallback §2.2 (mapel guru → `keterangan` → label sumber jadwal). Pada data dev saat ini `keterangan` berisi teks generik `"Jadwal"`, dan fallback mapel-guru juga belum menghasilkan apa pun karena tabel `mapel` kosong — hasilnya baru informatif setelah data master dilengkapi.
- Tugas #4 wajib membuat kolom menampilkan blok jadwal saat `row.mapel || row.guru || row.jenis_jadwal` terisi, bukan hanya saat `row.mapel` ada.
- Relasi `labkom`/`ruang_ajaran` dan data `mapel` adalah masalah **data**, bukan skema; perbaikannya di luar cakupan issue ini (tidak ada migrasi baru).

## 10. Hasil verifikasi (tugas #6)

Dijalankan pada 2026-11-17 pada branch `api` @ `399ee6d` (sebelum commit dokumentasi ini).

### Ringkasan commit

| Tugas | Commit |
|---|---|
| 1. docs(plan) diagnosis | `0adae49` |
| 2. feat(service) fallback | `09d82c8` |
| 3. test(unit) fallback | `6bd01bf` |
| 4. feat(ui) render tahan mapel null | `623baba` |
| 5. test(feature) web props fallback | `399ee6d` |
| 6. docs(plan) verifikasi & checklist | commit ini |

### Perintah verifikasi (§6)

| # | Perintah | Hasil |
|---|---|---|
| 1 | `php artisan tinker --execute="..."` (diagnosis `matchBatch()` 5 log terakhir) | 5 log, seluruh hasil `null` (sesuai temuan §9) |
| 2 | `php artisan test --filter=AttendanceScheduleMatcherTest` | 20 passed (67 assertions), 1.09s |
| 3 | `php artisan test --filter=AttendanceScheduleMatchingTest` | 10 passed (158 assertions), 1.10s |
| 4 | `php artisan test` | 160 passed (1032 assertions), 3.80s |
| 5 | `./vendor/bin/pint --test app/Services/AttendanceScheduleMatcher.php app/Http/Controllers/DataController.php` | `{"tool":"pint","result":"passed"}` |
| 6 | `npm run build` | sukses, `✓ built in 2.06s` → `public/build/` |

Verifikasi tambahan:
- Uji UI Playwright pada `/data` (tugas #4): baris pinjaman menampilkan `Peminjaman Lab` + badge `Pinjaman` + `15:30 - 16:30`; baris ajaran tanpa `mapel_id` menampilkan `Praktikum Jaringan` + guru + `14:30 - 15:00`; baris tanpa jadwal tetap `—` → `UI_CHECK=passed`.

### Catatan cakupan

- Tidak ada perubahan `database/migrations/**`, `app/Models/**`, `routes/**`, `composer.json`, `package.json`, `AbsensiController`, `ManagementClassController`, maupun `Api/LogAksesController`.
- File diubah: `app/Services/AttendanceScheduleMatcher.php`, `resources/js/Pages/Data/Index.jsx`, `tests/Unit/Services/AttendanceScheduleMatcherTest.php`, `tests/Feature/AttendanceScheduleMatchingTest.php`, `plan.md`.
- Karena `phpunit.xml` memakai database dev `absensi_lab` + `RefreshDatabase`, DB di-backup sebelum tiap sesi test dan dipulihkan setelahnya. State akhir terverifikasi: `log_akses: 6`, `jadwal_ajaran: 1`, `mapel: 0`.
- Pertanyaan terbuka §8 sengaja tidak dijawab (menunggu keputusan pemilik produk). Catatan §9 tetap berlaku: pada data dev saat ini `labkom` kosong dan mapel belum diisi, sehingga baris hasil scan nyata masih menampilkan `—` sampai data master dilengkapi — perbaikan kode hanya memastikan jadwal yang **cocok** selalu punya teks informatif.
