<?php

use App\Services\AttendanceScheduleMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Unit test Dynamic Schedule Matcher (issue #26, tugas #2).
 *
 * Fixture minimal: satu labkom/ruang, dua kelas, dua guru, satu siswa,
 * satu mapel reguler + satu mapel pinjaman, dan satu jadwal reguler Senin
 * 08:00–09:00.
 *
 * `v_scan_lookup` ikut diuji lewat skenario scan yang hanya membawa uid.
 *
 * Sejak issue #27, file ini juga menguji fallback nama mapel saat
 * `mapel_id` NULL: mapel guru PJ → `keterangan` → label sumber jadwal.
 *
 * Sejak issue #28, ditambah skenario ruangan manual tanpa `labkom_id`
 * (`ruang_ajaran.labkom_id` NULL), buffer masuk 60 menit, dan jadwal nyata
 * kelas X.1 dengan `mapel_id` NULL + `keterangan` "test".
 */
beforeEach(function () {
    $this->matcher = new AttendanceScheduleMatcher;

    $this->lokasiLabId = DB::table('lokasi')->insertGetId([
        'nama_lokasi' => 'Labkom Matcher',
        'jenis' => 'lab',
    ]);

    $this->lokasiLainId = DB::table('lokasi')->insertGetId([
        'nama_lokasi' => 'Gerbang Matcher',
        'jenis' => 'gerbang',
    ]);

    $this->labkomId = DB::table('labkom')->insertGetId([
        'lokasi_id' => $this->lokasiLabId,
        'total_komputer' => 32,
        'jumlah_baris' => 8,
        'jumlah_kolom' => 4,
    ]);

    $this->ruangId = DB::table('ruang_ajaran')->insertGetId([
        'labkom_id' => $this->labkomId,
        'nama_ruangan' => 'Labkom Matcher',
        'kapasitas' => 32,
    ]);

    $this->kelasId = DB::table('kelas')->insertGetId([
        'nama_kelas' => 'X.1',
        'tingkat' => 'X',
        'tahun_ajaran' => '2026/2027',
    ]);

    $this->kelasLainId = DB::table('kelas')->insertGetId([
        'nama_kelas' => 'X.2',
        'tingkat' => 'X',
        'tahun_ajaran' => '2026/2027',
    ]);

    $this->guruId = DB::table('pengguna')->insertGetId([
        'tipe' => 'guru',
        'nama' => 'Guru Mapel',
        'status_aktif' => 'aktif',
    ]);
    DB::table('guru')->insert(['id' => $this->guruId, 'nip' => 'MATCHER-NIP-1']);

    $this->guruOverrideId = DB::table('pengguna')->insertGetId([
        'tipe' => 'guru',
        'nama' => 'Guru PJ Jadwal',
        'status_aktif' => 'aktif',
    ]);
    DB::table('guru')->insert(['id' => $this->guruOverrideId, 'nip' => 'MATCHER-NIP-2']);

    $this->siswaPenggunaId = DB::table('pengguna')->insertGetId([
        'tipe' => 'siswa',
        'nama' => 'Siswa Matcher',
        'status_aktif' => 'aktif',
    ]);
    DB::table('siswa')->insert([
        'pengguna_id' => $this->siswaPenggunaId,
        'nisn' => 'MATCHER-NISN',
        'tahun_masuk' => 2026,
        'kelas_id' => $this->kelasId,
    ]);
    DB::table('rfid_card')->insert([
        'uid' => 'MATCHER-UID',
        'nisn' => 'MATCHER-NISN',
        'status' => 'aktif',
    ]);

    $this->mapelAjaranId = DB::table('mapel')->insertGetId([
        'kode_mapel' => 'MTR',
        'nama_mapel' => 'Mapel Reguler',
        'kelompok' => 'wajib',
        'guru_id' => $this->guruId,
    ]);

    $this->mapelPinjamanId = DB::table('mapel')->insertGetId([
        'kode_mapel' => 'MTP',
        'nama_mapel' => 'Mapel Pinjaman',
        'kelompok' => 'praktik',
        'guru_id' => $this->guruId,
    ]);

    DB::table('jadwal_ajaran')->insert([
        'hari' => 'senin',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'mapel_id' => $this->mapelAjaranId,
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'guru_id' => $this->guruOverrideId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 2026-11-16 adalah hari Senin.
    $this->at = fn (string $time) => (string) CarbonImmutable::parse(
        '2026-11-16 '.$time,
        AttendanceScheduleMatcher::TIMEZONE
    )->timestamp;

    $this->scan = fn (string $time, array $override = []) => array_merge([
        'uid' => 'MATCHER-UID',
        'lokasi_id' => $this->lokasiLabId,
        'tipe' => 'siswa',
        'kelas_id' => $this->kelasId,
        'waktu_scan' => ($this->at)($time),
    ], $override);

    // Helper jadwal reguler tambahan (default 10:00–11:00) untuk uji fallback.
    $this->insertJadwalAjaran = function (array $override = []) {
        return DB::table('jadwal_ajaran')->insertGetId(array_merge([
            'hari' => 'senin',
            'jam_mulai' => '10:00:00',
            'jam_selesai' => '11:00:00',
            'mapel_id' => null,
            'ruang_ajaran_id' => $this->ruangId,
            'kelas_id' => $this->kelasId,
            'guru_id' => $this->guruOverrideId,
            'keterangan' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $override));
    };

    // Helper ruangan manual tanpa labkom (kasus nyata issue #28).
    $this->insertRuangManual = function (string $nama) {
        return DB::table('ruang_ajaran')->insertGetId([
            'labkom_id' => null,
            'nama_ruangan' => $nama,
            'kapasitas' => 40,
        ]);
    };
});

it('matches a scan exactly inside the lesson time', function () {
    $result = $this->matcher->matchOne(($this->scan)('08:30'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->mapel->toBe('Mapel Reguler')
        ->guru->toBe('Guru PJ Jadwal')
        ->jam_mulai->toBe('08:00')
        ->jam_selesai->toBe('09:00')
        ->dalam_buffer->toBeTrue();
});

it('matches a scan inside the 60-minute entry buffer before the lesson', function () {
    // Batas bawah buffer masuk: 08:00 - 60 menit = 07:00.
    $result = $this->matcher->matchOne(($this->scan)('07:30'));

    expect($result)
        ->not->toBeNull()
        ->mapel->toBe('Mapel Reguler')
        ->dalam_buffer->toBeFalse();
});

it('matches a scan inside the 30-minute buffer after the lesson', function () {
    // Batas atas buffer: 09:00 + 30 menit = 09:30.
    $result = $this->matcher->matchOne(($this->scan)('09:30'));

    expect($result)
        ->not->toBeNull()
        ->mapel->toBe('Mapel Reguler')
        ->dalam_buffer->toBeFalse();
});

it('returns null for a scan outside the time buffer', function (string $time) {
    expect($this->matcher->matchOne(($this->scan)($time)))->toBeNull();
})->with([
    'satu menit sebelum buffer masuk' => ['06:59'],
    'satu menit setelah buffer' => ['09:31'],
    'jauh sebelum pelajaran' => ['06:00'],
    'jauh setelah pelajaran' => ['11:00'],
]);

it('prefers jadwal_pinjaman over jadwal_ajaran on the same slot', function () {
    $this->matcher = new AttendanceScheduleMatcher;

    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $this->mapelPinjamanId,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Matcher',
            'email' => 'peminjam.matcher@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('08:10'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Mapel Pinjaman')
        ->guru->toBe('Guru Mapel');
});

it('does not apply a pinjaman to a scan on a different date', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $this->mapelPinjamanId,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Lain Tanggal',
            'email' => 'peminjam.tanggal@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-17',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Scan Senin 16 Nov tidak boleh memakai pinjaman tanggal 17 Nov.
    expect($this->matcher->matchOne(($this->scan)('08:10')))
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->mapel->toBe('Mapel Reguler');

    // Scan Selasa 17 Nov memakai pinjaman tanggal tersebut.
    $selasa = (string) CarbonImmutable::parse(
        '2026-11-17 08:10:00',
        AttendanceScheduleMatcher::TIMEZONE
    )->timestamp;

    expect($this->matcher->matchOne(($this->scan)('08:10', [
        'waktu_scan' => $selasa,
    ])))
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Mapel Pinjaman');
});

it('returns null for a non-student scan', function () {
    $scan = ($this->scan)('08:10', [
        'tipe' => 'guru',
        'kelas_id' => null,
    ]);

    expect($this->matcher->matchOne($scan))->toBeNull();
});

it('ignores a student from another class', function () {
    $result = $this->matcher->matchOne(($this->scan)('08:10', [
        'kelas_id' => $this->kelasLainId,
    ]));

    expect($result)->toBeNull();
});

it('requires the reader location to belong to the schedule labkom', function () {
    $result = $this->matcher->matchOne(($this->scan)('08:10', [
        'lokasi_id' => $this->lokasiLainId,
    ]));

    expect($result)->toBeNull();
});

it('resolves tipe and kelas_id from v_scan_lookup when scan only has uid', function () {
    $result = $this->matcher->matchOne([
        'uid' => 'MATCHER-UID',
        'lokasi_id' => $this->lokasiLabId,
        'waktu_scan' => ($this->at)('08:10'),
    ]);

    expect($result)
        ->not->toBeNull()
        ->mapel->toBe('Mapel Reguler')
        ->kelas_id->toBe($this->kelasId);
});

it('matches a batch while preserving keys and null results', function () {
    $results = $this->matcher->matchBatch([
        'cocok' => ($this->scan)('08:10'),
        'luar' => ($this->scan)('12:00'),
        'guru' => ($this->scan)('08:10', ['tipe' => 'guru', 'kelas_id' => null]),
    ]);

    expect(array_keys($results))->toEqualCanonicalizing(['cocok', 'luar', 'guru'])
        ->and($results['cocok'])->not->toBeNull()
        ->and($results['cocok']['mapel'])->toBe('Mapel Reguler')
        ->and($results['luar'])->toBeNull()
        ->and($results['guru'])->toBeNull();
});

it('falls back to the first mapel taught by the schedule guru when mapel_id is null', function () {
    ($this->insertJadwalAjaran)([
        'guru_id' => $this->guruId,
        'keterangan' => 'Praktikum Guru',
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->mapel->toBe('Mapel Reguler')
        ->mapel_id->toBeNull()
        ->guru->toBe('Guru Mapel')
        ->jam_mulai->toBe('10:00')
        ->jam_selesai->toBe('11:00');
});

it('falls back to the schedule keterangan when neither mapel nor guru mapel exists', function () {
    ($this->insertJadwalAjaran)([
        'keterangan' => 'Praktikum Jaringan',
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15'));

    expect($result)
        ->not->toBeNull()
        ->mapel->toBe('Praktikum Jaringan')
        ->mapel_id->toBeNull()
        ->guru->toBe('Guru PJ Jadwal');
});

it('uses the recurring schedule label when mapel and keterangan are absent', function () {
    ($this->insertJadwalAjaran)();

    $result = $this->matcher->matchOne(($this->scan)('10:15'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->mapel->toBe('Jadwal Lab Reguler')
        ->mapel_id->toBeNull();
});

it('falls back to keterangan for a pinjaman without mapel_id', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => null,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Fallback Keterangan',
            'email' => 'peminjam.fallback.keterangan@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '13:00:00',
        'jam_selesai' => '14:00:00',
        'keterangan' => 'Praktikum Jaringan',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('13:15'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Praktikum Jaringan')
        ->mapel_id->toBeNull()
        ->guru->toBe('Peminjam Fallback Keterangan');
});

it('uses the pinjaman label when a one-time schedule has no mapel or keterangan', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => null,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Fallback Label',
            'email' => 'peminjam.fallback.label@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '13:00:00',
        'jam_selesai' => '14:00:00',
        'keterangan' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('13:15'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Peminjaman Lab')
        ->mapel_id->toBeNull()
        ->guru->toBe('Peminjam Fallback Label');
});

it('keeps the explicit mapel ahead of the guru mapel fallback', function () {
    ($this->insertJadwalAjaran)([
        'mapel_id' => $this->mapelPinjamanId,
        'guru_id' => $this->guruId,
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15'));

    expect($result)
        ->not->toBeNull()
        ->mapel->toBe('Mapel Pinjaman')
        ->mapel_id->toBe($this->mapelPinjamanId)
        ->guru->toBe('Guru Mapel');
});

it('matches a manual room schedule through reader name overlap when labkom_id is null', function () {
    $readerLokasiId = DB::table('lokasi')->insertGetId([
        'nama_lokasi' => 'Labkom',
        'jenis' => 'lab',
    ]);

    // Lokasi lab kedua agar keberhasilan bukan karena fallback "satu-satunya lab".
    DB::table('lokasi')->insert([
        'nama_lokasi' => 'Labkom Cadangan',
        'jenis' => 'lab',
    ]);

    $ruangManualId = ($this->insertRuangManual)('Labkomputer');

    ($this->insertJadwalAjaran)([
        'ruang_ajaran_id' => $ruangManualId,
        'guru_id' => $this->guruId,
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15', [
        'lokasi_id' => $readerLokasiId,
    ]));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->ruang_ajaran_id->toBe($ruangManualId)
        ->mapel->toBe('Mapel Reguler')
        ->dalam_buffer->toBeTrue();
});

it('falls back to the only lab location for a manual room with an unrelated name', function () {
    $ruangManualId = ($this->insertRuangManual)('Ruang Server');

    ($this->insertJadwalAjaran)([
        'ruang_ajaran_id' => $ruangManualId,
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15'));

    expect($result)
        ->not->toBeNull()
        ->ruang_ajaran_id->toBe($ruangManualId)
        ->jam_mulai->toBe('10:00');
});

it('rejects a manual room schedule when the reader is not a lab location', function () {
    $ruangManualId = ($this->insertRuangManual)('Labkomputer');

    ($this->insertJadwalAjaran)([
        'ruang_ajaran_id' => $ruangManualId,
    ]);

    $result = $this->matcher->matchOne(($this->scan)('10:15', [
        'lokasi_id' => $this->lokasiLainId,
    ]));

    expect($result)->toBeNull();
});

it('matches an X.1 scan within the 60-minute entry buffer of a 15:00 lesson', function () {
    ($this->insertJadwalAjaran)([
        'jam_mulai' => '15:00:00',
        'jam_selesai' => '17:00:00',
    ]);

    // Kasus nyata issue #28: scan 14:06 untuk jadwal mulai 15:00.
    $result = $this->matcher->matchOne(($this->scan)('14:06'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->kelas_id->toBe($this->kelasId)
        ->jam_mulai->toBe('15:00')
        ->jam_selesai->toBe('17:00')
        ->dalam_buffer->toBeFalse();
});

it('rejects a scan just outside the 60-minute entry buffer', function () {
    ($this->insertJadwalAjaran)([
        'jam_mulai' => '15:00:00',
        'jam_selesai' => '17:00:00',
    ]);

    // 13:59 adalah 61 menit sebelum jam mulai.
    expect($this->matcher->matchOne(($this->scan)('13:59')))->toBeNull();
});

it('shows the keterangan for a real-world style manual room scan without mapel_id', function () {
    $ruangManualId = ($this->insertRuangManual)('Labkomputer');

    ($this->insertJadwalAjaran)([
        'ruang_ajaran_id' => $ruangManualId,
        'guru_id' => $this->guruOverrideId,
        'keterangan' => 'test',
        'jam_mulai' => '15:00:00',
        'jam_selesai' => '17:00:00',
    ]);

    $result = $this->matcher->matchOne(($this->scan)('15:05'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('ajaran')
        ->mapel_id->toBeNull()
        ->mapel->toBe('test')
        ->guru->toBe('Guru PJ Jadwal')
        ->kelas_id->toBe($this->kelasId)
        ->dalam_buffer->toBeTrue();
});

it('prefers jadwal_pinjaman when times collide exactly with the recurring schedule', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $this->mapelPinjamanId,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Collisi',
            'email' => 'peminjam.collisi@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('08:10'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Mapel Pinjaman')
        ->guru->toBe('Guru Mapel')
        ->jam_mulai->toBe('08:00')
        ->jam_selesai->toBe('09:00')
        ->dalam_buffer->toBeTrue();
});

it('prioritizes a pinjaman when its interval only partially overlaps the recurring schedule', function () {
    ($this->insertJadwalAjaran)([
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '10:00:00',
    ]);

    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $this->mapelPinjamanId,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Partial',
            'email' => 'peminjam.partial@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '09:00:00',
        'jam_selesai' => '11:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('09:15'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Mapel Pinjaman')
        ->guru->toBe('Guru Mapel')
        ->jam_mulai->toBe('09:00')
        ->jam_selesai->toBe('11:00');
});

it('suppresses the recurring schedule when the room is borrowed by another class', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $this->mapelPinjamanId,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Kosedul',
            'email' => 'peminjam.kosedul@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => $this->kelasLainId,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Siswa X.1 di lab yang dipinjam X.2 pada tanggal itu tidak mendapat jadwal reguler.
    expect($this->matcher->matchOne(($this->scan)('08:10')))->toBeNull();
});

it('matches a general room pinjaman for any student class', function () {
    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => null,
        'peminjam_user_id' => DB::table('users')->insertGetId([
            'name' => 'Peminjam Umum Matcher',
            'email' => 'peminjam.umum.matcher@example.test',
            'password' => 'x',
        ]),
        'ruang_ajaran_id' => $this->ruangId,
        'kelas_id' => null,
        'tanggal' => '2026-11-16',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'keterangan' => 'Peminjaman Umum Matcher',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $result = $this->matcher->matchOne(($this->scan)('08:10'));

    expect($result)
        ->not->toBeNull()
        ->jenis_jadwal->toBe('pinjaman')
        ->mapel->toBe('Peminjaman Umum Matcher')
        ->guru->toBe('Peminjam Umum Matcher');
});
