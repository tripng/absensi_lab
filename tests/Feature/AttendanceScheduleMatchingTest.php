<?php

use App\Models\User;
use App\Services\AttendanceScheduleMatcher;
use Carbon\CarbonImmutable;
use Database\Seeders\MasterTablesSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Feature test integrasi Dynamic Schedule Matcher (issue #26, tugas #5).
 *
 * Memverifikasi bahwa info mata pelajaran & guru benar-benar sampai ke:
 *   - props Inertia halaman /data (tabel absensi web),
 *   - response JSON endpoint /api/data/log-akses.
 *
 * Master data diambil dari MasterTablesSeeder (labkom, ruang_ajaran, kelas X.1,
 * guru, mapel Pemrograman Dasar, admin user), lalu ditambah satu siswa + kartu
 * RFID + jadwal reguler Senin 08:00–09:00.
 */
beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);

    $this->lokasiLabId = DB::table('lokasi')->where('jenis', 'lab')->value('id');
    $this->ruangId = DB::table('ruang_ajaran')->value('id');
    $this->kelasId = DB::table('kelas')->where('nama_kelas', 'X.1')->value('id');
    $this->guruId = DB::table('guru')->value('id');
    $this->guruNip = DB::table('guru')->value('nip');
    $this->guruNama = DB::table('pengguna')->where('id', $this->guruId)->value('nama');
    $this->mapelId = DB::table('mapel')->where('kode_mapel', 'PDP')->value('id');
    $this->mapelNama = DB::table('mapel')->where('id', $this->mapelId)->value('nama_mapel');

    $siswaPenggunaId = DB::table('pengguna')->insertGetId([
        'tipe' => 'siswa',
        'nama' => 'Siswa Feature Matcher',
        'status_aktif' => 'aktif',
    ]);

    DB::table('siswa')->insert([
        'pengguna_id' => $siswaPenggunaId,
        'nisn' => 'FEATURE-MATCHER-NISN',
        'tahun_masuk' => 2026,
        'kelas_id' => $this->kelasId,
    ]);

    DB::table('rfid_card')->insert([
        [
            'uid' => 'FEATURE-MATCHER-SISWA',
            'nisn' => 'FEATURE-MATCHER-NISN',
            'status' => 'aktif',
        ],
        [
            'uid' => 'FEATURE-MATCHER-GURU',
            'nisn' => $this->guruNip,
            'status' => 'aktif',
        ],
    ]);

    DB::table('jadwal_ajaran')->insert([
        'hari' => 'senin',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'mapel_id' => $this->mapelId,
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'guru_id' => $this->guruId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->insertScan = function (string $uid, string $datetime, string $jenis = 'masuk') {
        DB::table('log_akses')->insert([
            'uid' => $uid,
            'lokasi_id' => $this->lokasiLabId,
            'jenis' => $jenis,
            'waktu_scan' => (string) CarbonImmutable::parse(
                $datetime,
                AttendanceScheduleMatcher::TIMEZONE
            )->timestamp,
            'status' => 'berhasil',
            'keterangan' => null,
            'status_sync' => 0,
        ]);
    };

    $this->apiHeaders = function (): array {
        $user = User::where('email', 'admin@absensi.com')->firstOrFail();

        return [
            'Authorization' => 'Bearer '.$user->createToken('feature-matcher')->plainTextToken,
            'Accept' => 'application/json',
        ];
    };
});

it('exposes matched mapel and guru in the web attendance table props', function () {
    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 08:10:00');

    $this->get('/data')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Data/Index')
            ->has('absensi.data', 1)
            ->where('absensi.data.0.mapel', $this->mapelNama)
            ->where('absensi.data.0.guru', $this->guruNama)
            ->where('absensi.data.0.jenis_jadwal', 'ajaran')
            ->where('absensi.data.0.jam_pelajaran', '08:00 - 09:00')
        );
});

it('exposes null schedule fields on the web table for unmatched and non-student scans', function () {
    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 12:00:00', 'keluar');
    ($this->insertScan)('FEATURE-MATCHER-GURU', '2026-11-16 08:15:00');

    $this->get('/data')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Data/Index')
            ->has('absensi.data', 2)
            // Urutan query: waktu_scan DESC → 12:00 (siswa di luar buffer) dulu.
            ->where('absensi.data.0.tipe', 'siswa')
            ->where('absensi.data.0.mapel', null)
            ->where('absensi.data.0.guru', null)
            ->where('absensi.data.0.jenis_jadwal', null)
            ->where('absensi.data.0.jam_pelajaran', null)
            ->where('absensi.data.1.tipe', 'guru')
            ->where('absensi.data.1.mapel', null)
        );
});

it('filters the web table by the existing date and class filters without losing mapel info', function () {
    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 08:10:00');

    $this->get('/data?start_date=2026-11-16&end_date=2026-11-16&kelas=X.1')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('absensi.data', 1)
            ->where('absensi.data.0.kelas', 'X.1')
            ->where('absensi.data.0.mapel', $this->mapelNama)
            ->where('absensi.data.0.guru', $this->guruNama)
        );
});

it('exposes matched mapel and guru in the API log-akses response', function () {
    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 08:10:00');

    $this->withHeaders(($this->apiHeaders)())
        ->getJson('/api/data/log-akses')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uid', 'FEATURE-MATCHER-SISWA')
        ->assertJsonPath('data.0.mapel', $this->mapelNama)
        ->assertJsonPath('data.0.guru', $this->guruNama)
        ->assertJsonPath('data.0.jenis_jadwal', 'ajaran')
        ->assertJsonPath('data.0.jam_pelajaran', '08:00 - 09:00');
});

it('returns null schedule fields in the API for unmatched and non-student scans', function () {
    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 12:00:00', 'keluar');
    ($this->insertScan)('FEATURE-MATCHER-GURU', '2026-11-16 08:15:00');

    // id DESC → baris guru (insert terakhir) lebih dulu.
    $this->withHeaders(($this->apiHeaders)())
        ->getJson('/api/data/log-akses')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.uid', 'FEATURE-MATCHER-GURU')
        ->assertJsonPath('data.0.mapel', null)
        ->assertJsonPath('data.0.guru', null)
        ->assertJsonPath('data.0.jenis_jadwal', null)
        ->assertJsonPath('data.0.jam_pelajaran', null)
        ->assertJsonPath('data.1.uid', 'FEATURE-MATCHER-SISWA')
        ->assertJsonPath('data.1.mapel', null);
});

it('prioritizes jadwal_pinjaman over jadwal_ajaran in the API response', function () {
    $pinjamanMapelId = DB::table('mapel')->insertGetId([
        'kode_mapel' => 'PJM',
        'nama_mapel' => 'Mapel Pinjaman Feature',
        'kelompok' => 'praktik',
        'guru_id' => $this->guruId,
    ]);

    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $pinjamanMapelId,
        'peminjam_user_id' => User::where('email', 'admin@absensi.com')->value('id'),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    ($this->insertScan)('FEATURE-MATCHER-SISWA', '2026-11-16 08:10:00');

    $this->withHeaders(($this->apiHeaders)())
        ->getJson('/api/data/log-akses')
        ->assertOk()
        ->assertJsonPath('data.0.mapel', 'Mapel Pinjaman Feature')
        ->assertJsonPath('data.0.guru', $this->guruNama)
        ->assertJsonPath('data.0.jenis_jadwal', 'pinjaman')
        ->assertJsonPath('data.0.jam_pelajaran', '08:00 - 09:00');
});
