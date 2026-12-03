<?php

use App\Models\User;
use Database\Seeders\MasterTablesSeeder;
use Database\Seeders\StudentEnrollmentSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);
    $this->artisan('db:seed', ['--class' => StudentEnrollmentSeeder::class]);

    $this->user = User::where('email', 'admin@absensi.com')->firstOrFail();

    $this->headers = [
        'Authorization' => 'Bearer '.$this->user->createToken('data-api-test')->plainTextToken,
        'Accept' => 'application/json',
    ];

    $rfidUid = DB::table('rfid_card')->value('uid');
    $lokasiId = DB::table('lokasi')->value('id');
    $kelasId = DB::table('kelas')->value('id');
    $guruId = DB::table('guru')->value('id');
    $mapelId = DB::table('mapel')->value('id');
    $ruangId = DB::table('ruang_ajaran')->value('id');

    DB::table('log_akses')->insert([
        'uid' => $rfidUid,
        'lokasi_id' => $lokasiId,
        'jenis' => 'masuk',
        'waktu_scan' => (string) now()->timestamp,
        'status' => 'berhasil',
        'keterangan' => null,
        'status_sync' => 0,
    ]);

    DB::table('jadwal_ajaran')->insert([
        'hari' => 'senin',
        'jam_mulai' => '08:00:00',
        'jam_selesai' => '09:00:00',
        'mapel_id' => $mapelId,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'guru_id' => $guruId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('jadwal_pinjaman')->insert([
        'mapel_id' => $mapelId,
        'peminjam_user_id' => $this->user->id,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'tanggal' => '2026-10-28',
        'jam_mulai' => '09:00:00',
        'jam_selesai' => '10:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

it('requires a sanctum token', function () {
    $this->getJson('/api/data/pengguna')->assertUnauthorized();
});

it('returns a non-empty data array for %s', function (string $path, array $fields) {
    $response = $this->withHeaders($this->headers)->getJson($path)->assertOk();

    $response->assertJsonStructure(['data']);
    expect($response->json('data'))->toBeArray()->not->toBeEmpty();

    foreach ($fields as $field) {
        expect($response->json('data.0'))->toHaveKey($field);
    }
})->with([
    'lokasi' => ['/api/data/lokasi', ['id', 'nama_lokasi', 'jenis']],
    'labkom' => ['/api/data/labkom', ['id', 'lokasi_id', 'total_komputer']],
    'pengguna' => ['/api/data/pengguna', ['id', 'tipe', 'nama']],
    'kelas' => ['/api/data/kelas', ['id', 'nama_kelas']],
    'guru' => ['/api/data/guru', ['id', 'nip', 'jabatan']],
    'siswa' => ['/api/data/siswa', ['nisn', 'pengguna_id', 'kelas_id']],
    'rfid-card' => ['/api/data/rfid-card', ['uid', 'nisn', 'status']],
    'log-akses' => ['/api/data/log-akses', ['id', 'uid', 'lokasi_id', 'jenis', 'waktu_scan', 'status']],
    'mapel' => ['/api/data/mapel', ['id', 'kode_mapel', 'nama_mapel']],
    'ruang-ajaran' => ['/api/data/ruang-ajaran', ['id', 'nama_ruangan']],
    'jadwal-ajaran' => ['/api/data/jadwal-ajaran', ['id', 'hari', 'kelas_id']],
    'jadwal-pinjaman' => ['/api/data/jadwal-pinjaman', ['id', 'mapel_id', 'peminjam_user_id']],
    'academic-years' => ['/api/data/academic-years', ['id', 'name']],
    'student-enrollments' => ['/api/data/student-enrollments', ['id', 'student_id', 'class_id']],
    'v-scan-lookup' => ['/api/data/v-scan-lookup', ['pengguna_id', 'tipe', 'nama']],
]);

it('returns pagination meta and eager loaded relations for log akses', function () {
    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/log-akses?page=1&per_page=10')
        ->assertOk()
        ->assertJsonStructure([
            'data',
            'meta' => ['current_page', 'per_page', 'total', 'last_page', 'from', 'to'],
        ])
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.last_page', 1);

    expect($response->json('data.0.rfid_card'))
        ->toHaveKeys(['uid', 'nisn', 'status'])
        ->not->toHaveKey('pengguna');
    expect($response->json('data.0.lokasi'))->toHaveKey('nama_lokasi');
});

it('does not expose password fields on jadwal pinjaman peminjam', function () {
    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/jadwal-pinjaman')
        ->assertOk();

    expect($response->getContent())->not->toContain('password')
        ->and($response->getContent())->not->toContain('remember_token');

    $peminjam = $response->json('data.0.peminjam');

    expect($peminjam)->toHaveKeys(['id', 'name', 'email'])
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');
});
