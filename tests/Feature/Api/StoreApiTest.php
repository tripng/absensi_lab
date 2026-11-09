<?php

use App\Models\User;
use Database\Seeders\MasterTablesSeeder;
use Database\Seeders\StudentEnrollmentSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);
    $this->artisan('db:seed', ['--class' => StudentEnrollmentSeeder::class]);

    $user = User::where('email', 'admin@absensi.com')->firstOrFail();

    $this->headers = [
        'Authorization' => 'Bearer '.$user->createToken('store-api-test')->plainTextToken,
        'Accept' => 'application/json',
    ];
});

it('requires a sanctum token for %s', function (string $path, array $payload) {
    $this->withHeaders(['Accept' => 'application/json'])
        ->postJson($path, $payload)
        ->assertUnauthorized();
})->with([
    'kelas' => ['/api/kelas', ['data' => [['nama_kelas' => 'ZZ.AUTH']]]],
    'siswa' => ['/api/siswa', ['data' => [['nama' => 'Auth', 'nisn' => '9990000000', 'tahun_masuk' => 2026]]]],
    'student-enrollments' => ['/api/student-enrollments', ['data' => [
        ['student_id' => 1, 'class_id' => 1, 'academic_year_id' => 1],
    ]]],
]);

it('stores kelas while counting existing and in-payload duplicates', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/kelas', [
            'data' => [
                ['nama_kelas' => 'X.1', 'tingkat' => 'X', 'tahun_ajaran' => '2026/2027'],
                ['nama_kelas' => 'ZZ.KELAS-BARU', 'tingkat' => 'XI', 'tahun_ajaran' => '2026/2027'],
                ['nama_kelas' => 'ZZ.KELAS-BARU', 'tingkat' => 'XI', 'tahun_ajaran' => '2026/2027'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 2,
            'total_received' => 3,
        ]);

    expect(DB::table('kelas')->where('nama_kelas', 'ZZ.KELAS-BARU')->count())->toBe(1);
});

it('rejects an invalid kelas payload', function () {
    $before = DB::table('kelas')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/kelas', [
            'data' => [
                ['tingkat' => 'X', 'tahun_ajaran' => '2026/2027'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.nama_kelas');

    expect(DB::table('kelas')->count())->toBe($before);
});

it('stores a siswa with a shared-pk pengguna row and resolves kelas by name', function () {
    $kelasId = DB::table('kelas')->where('nama_kelas', 'X.2')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/siswa', [
            'data' => [
                [
                    'nama' => 'Budi Baru',
                    'nisn' => '9990001001',
                    'tahun_masuk' => 2026,
                    'kelas' => 'X.2',
                    'foto_path' => 'foto/budi.jpg',
                    'status_aktif' => 'nonaktif',
                ],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 0,
            'total_received' => 1,
        ]);

    $siswa = DB::table('siswa')->where('nisn', '9990001001')->first();

    expect($siswa)->not->toBeNull()
        ->and((int) $siswa->id)->toBe((int) DB::table('pengguna')->where('id', $siswa->id)->value('id'));

    $this->assertDatabaseHas('pengguna', [
        'id' => $siswa->id,
        'tipe' => 'siswa',
        'nama' => 'Budi Baru',
        'foto_path' => 'foto/budi.jpg',
        'status_aktif' => 'nonaktif',
    ]);
    $this->assertDatabaseHas('siswa', [
        'id' => $siswa->id,
        'kelas_id' => $kelasId,
    ]);
});

it('stores a siswa with null kelas_id when kelas does not match', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/siswa', [
            'data' => [
                ['nama' => 'Siti Tanpa Kelas', 'nisn' => '9990001003', 'tahun_masuk' => 2026, 'kelas' => 'TIDAK.ADA'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'inserted' => 1,
            'duplicates' => 0,
            'total_received' => 1,
        ]);

    $this->assertDatabaseHas('siswa', [
        'nisn' => '9990001003',
        'kelas_id' => null,
    ]);
});

it('counts existing and in-payload duplicate nisn as duplicates', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/siswa', [
            'data' => [
                ['nama' => 'Duplikat Lama', 'nisn' => '0061234567', 'tahun_masuk' => 2026],
                ['nama' => 'Budi Duplikat', 'nisn' => '9990001002', 'tahun_masuk' => 2026],
                ['nama' => 'Budi Duplikat Lain', 'nisn' => '9990001002', 'tahun_masuk' => 2026],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 2,
            'total_received' => 3,
        ]);

    expect(DB::table('siswa')->where('nisn', '9990001002')->count())->toBe(1)
        ->and(DB::table('pengguna')->where('nama', 'Duplikat Lama')->count())->toBe(0);
});

it('rejects an invalid siswa payload', function () {
    $before = DB::table('pengguna')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/siswa', [
            'data' => [
                ['nama' => 'Tanpa Nisn', 'tahun_masuk' => 2026],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.nisn');

    expect(DB::table('pengguna')->count())->toBe($before);
});

it('stores student enrollments with default status', function () {
    $studentId = DB::table('siswa')->where('nisn', '0067654321')->value('id');
    $classId = DB::table('kelas')
        ->where('nama_kelas', 'XI.1')
        ->where('tahun_ajaran', '2027/2028')
        ->value('id');
    $yearId = DB::table('academic_years')->where('name', '2027/2028')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => $studentId, 'class_id' => $classId, 'academic_year_id' => $yearId],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 0,
            'total_received' => 1,
        ]);

    $this->assertDatabaseHas('student_enrollments', [
        'student_id' => $studentId,
        'class_id' => $classId,
        'academic_year_id' => $yearId,
        'status' => 'active',
    ]);
});

it('counts existing and in-payload duplicate enrollment pairs as duplicates', function () {
    $ahmadId = DB::table('siswa')->where('nisn', '0061234567')->value('id');
    $sitiId = DB::table('siswa')->where('nisn', '0067654321')->value('id');
    $classX1 = DB::table('kelas')->where('nama_kelas', 'X.1')->value('id');
    $classXI1 = DB::table('kelas')
        ->where('nama_kelas', 'XI.1')
        ->where('tahun_ajaran', '2027/2028')
        ->value('id');
    $year2026 = DB::table('academic_years')->where('name', '2026/2027')->value('id');
    $year2027 = DB::table('academic_years')->where('name', '2027/2028')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => $ahmadId, 'class_id' => $classX1, 'academic_year_id' => $year2026, 'status' => 'promoted'],
                ['student_id' => $sitiId, 'class_id' => $classXI1, 'academic_year_id' => $year2027],
                ['student_id' => $sitiId, 'class_id' => $classXI1, 'academic_year_id' => $year2027],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 2,
            'total_received' => 3,
        ]);

    expect(DB::table('student_enrollments')
        ->where('student_id', $sitiId)
        ->where('academic_year_id', $year2027)
        ->count())->toBe(1);
});

it('rejects an enrollment with an invalid status', function () {
    $studentId = DB::table('siswa')->where('nisn', '0067654321')->value('id');
    $classId = DB::table('kelas')
        ->where('nama_kelas', 'XI.1')
        ->where('tahun_ajaran', '2027/2028')
        ->value('id');
    $yearId = DB::table('academic_years')->where('name', '2027/2028')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => $studentId, 'class_id' => $classId, 'academic_year_id' => $yearId, 'status' => 'bogus'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.status');

    $this->assertDatabaseMissing('student_enrollments', [
        'student_id' => $studentId,
        'academic_year_id' => $yearId,
    ]);
});

it('rejects enrollment payloads with missing foreign keys', function () {
    $before = DB::table('student_enrollments')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => 999999, 'class_id' => 999999, 'academic_year_id' => 999999],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'data.0.student_id',
            'data.0.class_id',
            'data.0.academic_year_id',
        ]);

    expect(DB::table('student_enrollments')->count())->toBe($before);
});
