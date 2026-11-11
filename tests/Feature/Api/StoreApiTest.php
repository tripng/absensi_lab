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
    'guru' => ['/api/guru', ['data' => [['nama' => 'Auth', 'nip' => '9990000001']]]],
    'student-enrollments' => ['/api/student-enrollments', ['data' => [
        ['student_id' => '0061234567', 'class_id' => 1, 'academic_year_id' => 1],
    ]]],
    'rfid-card' => ['/api/rfid-card', ['data' => [['uid' => 'ZZ.AUTH-CARD']]]],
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

it('stores a siswa with a separate pengguna row via pengguna_id and resolves kelas by name', function () {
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
        ->and($siswa->pengguna_id)->not->toBeNull();

    $this->assertDatabaseHas('pengguna', [
        'id' => $siswa->pengguna_id,
        'tipe' => 'siswa',
        'nama' => 'Budi Baru',
        'foto_path' => 'foto/budi.jpg',
        'status_aktif' => 'nonaktif',
    ]);
    $this->assertDatabaseHas('siswa', [
        'nisn' => '9990001001',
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

it('stores rfid cards for siswa and guru owners with default status', function () {
    $guruNip = DB::table('guru')->value('nip');

    $this->withHeaders($this->headers)
        ->postJson('/api/rfid-card', [
            'data' => [
                ['uid' => 'ZZ.CARD-SISWA', 'nisn' => '0061234567'],
                ['uid' => 'ZZ.CARD-GURU', 'nisn' => $guruNip],
                ['uid' => 'ZZ.CARD-OWNERLESS'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 3,
            'duplicates' => 0,
            'total_received' => 3,
        ]);

    $this->assertDatabaseHas('rfid_card', [
        'uid' => 'ZZ.CARD-SISWA',
        'nisn' => '0061234567',
        'status' => 'aktif',
    ]);
    $this->assertDatabaseHas('rfid_card', [
        'uid' => 'ZZ.CARD-GURU',
        'nisn' => $guruNip,
        'status' => 'aktif',
    ]);
    $this->assertDatabaseHas('rfid_card', [
        'uid' => 'ZZ.CARD-OWNERLESS',
        'nisn' => null,
        'status' => 'aktif',
    ]);
});

it('counts existing and in-payload duplicate rfid uid as duplicates', function () {
    $existingUid = DB::table('rfid_card')->value('uid');

    $this->withHeaders($this->headers)
        ->postJson('/api/rfid-card', [
            'data' => [
                ['uid' => $existingUid],
                ['uid' => 'ZZ.CARD-DUP', 'nisn' => '0061234567'],
                ['uid' => 'ZZ.CARD-DUP', 'nisn' => '0061234567'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 2,
            'total_received' => 3,
        ]);

    expect(DB::table('rfid_card')->where('uid', 'ZZ.CARD-DUP')->count())->toBe(1);
});

it('rejects an rfid card whose nisn matches neither siswa nor guru', function () {
    $before = DB::table('rfid_card')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/rfid-card', [
            'data' => [
                ['uid' => 'ZZ.CARD-BAD-OWNER', 'nisn' => '9999999999'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.nisn');

    expect(DB::table('rfid_card')->count())->toBe($before);
});

it('rejects an rfid card with an invalid status', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/rfid-card', [
            'data' => [
                ['uid' => 'ZZ.CARD-STATUS', 'nisn' => '0061234567', 'status' => 'bogus'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.status');

    $this->assertDatabaseMissing('rfid_card', ['uid' => 'ZZ.CARD-STATUS']);
});

it('stores a guru with a shared-PK pengguna row and persists optional fields', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/guru', [
            'data' => [
                [
                    'nama' => 'Guru Baru',
                    'nip' => '9990002001',
                    'jabatan' => 'Guru Biologi',
                    'foto_path' => 'foto/guru-baru.jpg',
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

    $guru = DB::table('guru')->where('nip', '9990002001')->first();

    expect($guru)->not->toBeNull()
        ->and($guru->jabatan)->toBe('Guru Biologi');

    $this->assertDatabaseHas('pengguna', [
        'id' => $guru->id,
        'tipe' => 'guru',
        'nama' => 'Guru Baru',
        'foto_path' => 'foto/guru-baru.jpg',
        'status_aktif' => 'nonaktif',
    ]);
});

it('counts a seeded guru nip as a duplicate', function () {
    $before = DB::table('pengguna')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/guru', [
            'data' => [
                ['nama' => 'Guru Duplikat Lama', 'nip' => '198001012005011001'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 0,
            'duplicates' => 1,
            'total_received' => 1,
        ]);

    expect(DB::table('pengguna')->count())->toBe($before)
        ->and(DB::table('pengguna')->where('nama', 'Guru Duplikat Lama')->count())->toBe(0);
});

it('stores the first of an in-payload duplicate guru nip and counts the rest', function () {
    $this->withHeaders($this->headers)
        ->postJson('/api/guru', [
            'data' => [
                ['nama' => 'Guru Ganda', 'nip' => '9990002002'],
                ['nama' => 'Guru Ganda Lain', 'nip' => '9990002002'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'inserted' => 1,
            'duplicates' => 1,
            'total_received' => 2,
        ]);

    expect(DB::table('guru')->where('nip', '9990002002')->count())->toBe(1)
        ->and(DB::table('pengguna')->where('nama', 'Guru Ganda')->count())->toBe(1)
        ->and(DB::table('pengguna')->where('nama', 'Guru Ganda Lain')->count())->toBe(0);
});

it('rejects a guru payload without nama or nip', function () {
    $beforeGuru = DB::table('guru')->count();
    $beforePengguna = DB::table('pengguna')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/guru', [
            'data' => [
                ['jabatan' => 'Guru Tanpa Identitas'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data.0.nama', 'data.0.nip']);

    expect(DB::table('guru')->count())->toBe($beforeGuru)
        ->and(DB::table('pengguna')->count())->toBe($beforePengguna);
});

it('rejects a guru with an invalid status_aktif', function () {
    $before = DB::table('pengguna')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/guru', [
            'data' => [
                ['nama' => 'Guru Status Salah', 'nip' => '9990002003', 'status_aktif' => 'bogus'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.status_aktif');

    expect(DB::table('pengguna')->count())->toBe($before)
        ->and(DB::table('guru')->where('nip', '9990002003')->count())->toBe(0);
});

it('stores student enrollments with default status', function () {
    $studentNisn = '0067654321';
    $classId = DB::table('kelas')
        ->where('nama_kelas', 'XI.1')
        ->where('tahun_ajaran', '2027/2028')
        ->value('id');
    $yearId = DB::table('academic_years')->where('name', '2027/2028')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => $studentNisn, 'class_id' => $classId, 'academic_year_id' => $yearId],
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
        'student_id' => $studentNisn,
        'class_id' => $classId,
        'academic_year_id' => $yearId,
        'status' => 'active',
    ]);
});

it('counts existing and in-payload duplicate enrollment pairs as duplicates', function () {
    $ahmadNisn = '0061234567';
    $sitiNisn = '0067654321';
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
                ['student_id' => $ahmadNisn, 'class_id' => $classX1, 'academic_year_id' => $year2026, 'status' => 'promoted'],
                ['student_id' => $sitiNisn, 'class_id' => $classXI1, 'academic_year_id' => $year2027],
                ['student_id' => $sitiNisn, 'class_id' => $classXI1, 'academic_year_id' => $year2027],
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
        ->where('student_id', $sitiNisn)
        ->where('academic_year_id', $year2027)
        ->count())->toBe(1);
});

it('rejects an enrollment with an invalid status', function () {
    $studentNisn = '0067654321';
    $classId = DB::table('kelas')
        ->where('nama_kelas', 'XI.1')
        ->where('tahun_ajaran', '2027/2028')
        ->value('id');
    $yearId = DB::table('academic_years')->where('name', '2027/2028')->value('id');

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => $studentNisn, 'class_id' => $classId, 'academic_year_id' => $yearId, 'status' => 'bogus'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('data.0.status');

    $this->assertDatabaseMissing('student_enrollments', [
        'student_id' => $studentNisn,
        'academic_year_id' => $yearId,
    ]);
});

it('rejects enrollment payloads with missing foreign keys', function () {
    $before = DB::table('student_enrollments')->count();

    $this->withHeaders($this->headers)
        ->postJson('/api/student-enrollments', [
            'data' => [
                ['student_id' => '9999999999', 'class_id' => 999999, 'academic_year_id' => 999999],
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
