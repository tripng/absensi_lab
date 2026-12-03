<?php

use App\Models\User;
use Database\Seeders\MasterTablesSeeder;
use Database\Seeders\StudentEnrollmentSeeder;
use Illuminate\Support\Facades\DB;

function dataApiSiswaQuerySeedStudents(int $count): void
{
    $now = now();
    $pengguna = [];

    for ($i = 1; $i <= $count; $i++) {
        $pengguna[] = [
            'tipe' => 'siswa',
            'nama' => sprintf('Query Test %04d', $i),
            'status_aktif' => 'aktif',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    DB::table('pengguna')->insert($pengguna);

    $penggunaIds = DB::table('pengguna')
        ->where('nama', 'like', 'Query Test %')
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $siswa = [];
    foreach ($penggunaIds as $index => $penggunaId) {
        $siswa[] = [
            'pengguna_id' => $penggunaId,
            'nisn' => sprintf('9%09d', $index + 1),
            'tahun_masuk' => 2026,
            'kelas_id' => null,
        ];
    }

    DB::table('siswa')->insert($siswa);
}

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);
    $this->artisan('db:seed', ['--class' => StudentEnrollmentSeeder::class]);

    $user = User::where('email', 'admin@absensi.com')->firstOrFail();

    $this->headers = [
        'Authorization' => 'Bearer '.$user->createToken('data-api-siswa-query-test')->plainTextToken,
        'Accept' => 'application/json',
    ];
});

it('returns the first 500 students ordered by nisn by default', function () {
    dataApiSiswaQuerySeedStudents(510);

    $nisns = DB::table('siswa')->orderBy('nisn')->pluck('nisn')->all();
    $total = count($nisns);

    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 500)
        ->assertJsonPath('meta.total', $total)
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', (int) ceil($total / 500))
        ->assertJsonPath('meta.from', 1)
        ->assertJsonPath('meta.to', 500);

    $data = $response->json('data');

    expect($data)->toHaveCount(500)
        ->and(array_column($data, 'nisn'))->toBe(array_slice($nisns, 0, 500))
        ->and($total)->toBeGreaterThan(500);
});

it('honours page and per_page offsets', function () {
    dataApiSiswaQuerySeedStudents(25);

    $nisns = DB::table('siswa')->orderBy('nisn')->pluck('nisn')->all();
    $total = count($nisns);

    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?page=2&per_page=10')
        ->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonPath('meta.total', $total)
        ->assertJsonPath('meta.last_page', (int) ceil($total / 10))
        ->assertJsonPath('meta.from', 11)
        ->assertJsonPath('meta.to', 20);

    $data = $response->json('data');

    expect($data)->toHaveCount(10)
        ->and(array_column($data, 'nisn'))->toBe(array_slice($nisns, 10, 10));
});

it('clamps per_page above the maximum to 500', function () {
    $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?per_page=9999')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 500);
});

it('falls back to the default per_page when the value is not numeric', function () {
    $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?per_page=abc')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 500);
});

it('filters by an exact nisn including leading zeroes', function () {
    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?nisn=0061234567')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.from', 1)
        ->assertJsonPath('meta.to', 1);

    $data = $response->json('data');

    expect($data)->toHaveCount(1)
        ->and($data[0]['nisn'])->toBe('0061234567');
});

it('returns an empty data array and zero total when nisn does not exist', function () {
    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?nisn=0000000000')
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('meta.from', null)
        ->assertJsonPath('meta.to', null);

    expect($response->json('data'))->toBe([]);
});

it('combines the nisn filter with an out of range page', function () {
    $response = $this->withHeaders($this->headers)
        ->getJson('/api/data/siswa?nisn=0061234567&page=2&per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.last_page', 1);

    expect($response->json('data'))->toBe([]);
});
