<?php

use Database\Seeders\JadwalAjaranSeeder;
use Database\Seeders\MasterTablesSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);
});

function seedJadwalAjaran(): void
{
    test()->artisan('db:seed', ['--class' => JadwalAjaranSeeder::class])->assertSuccessful();
}

it('seeds the 20 recurring schedules from jadwal.csv', function () {
    seedJadwalAjaran();

    expect(DB::table('jadwal_ajaran')->count())->toBe(20);
});

it('stores schedules with valid kelas, mapel, ruang, and guru foreign keys', function () {
    seedJadwalAjaran();

    $invalidForeignKeys = DB::table('jadwal_ajaran as j')
        ->leftJoin('kelas as k', 'k.id', '=', 'j.kelas_id')
        ->leftJoin('mapel as m', 'm.id', '=', 'j.mapel_id')
        ->leftJoin('ruang_ajaran as r', 'r.id', '=', 'j.ruang_ajaran_id')
        ->leftJoin('guru as g', 'g.id', '=', 'j.guru_id')
        ->where(function ($query) {
            $query->whereNull('k.id')
                ->orWhereNull('m.id')
                ->orWhereNull('r.id')
                ->orWhereNull('g.id');
        })
        ->count();

    expect($invalidForeignKeys)->toBe(0);

    $schedules = DB::table('jadwal_ajaran as j')
        ->join('kelas as k', 'k.id', '=', 'j.kelas_id')
        ->join('mapel as m', 'm.id', '=', 'j.mapel_id')
        ->join('ruang_ajaran as r', 'r.id', '=', 'j.ruang_ajaran_id')
        ->join('guru as g', 'g.id', '=', 'j.guru_id')
        ->select('j.*', 'k.nama_kelas', 'm.nama_mapel', 'r.nama_ruangan', 'g.id as guru_id_joined')
        ->get();

    expect($schedules)->toHaveCount(20);
    expect($schedules->pluck('nama_ruangan')->unique()->all())->toBe(['Labkom 1']);
    expect($schedules->pluck('nama_kelas')->unique()->sort()->values()->all())
        ->toBe(collect(range(1, 15))->map(fn ($i) => "X.{$i}")->sort()->values()->all());
    expect($schedules->pluck('nama_mapel')->unique()->sort()->values()->all())
        ->toBe(['Informatika', 'Koding']);
});

it('stores normalized lowercase days and valid HH:MM:SS time ranges', function () {
    seedJadwalAjaran();

    $schedules = DB::table('jadwal_ajaran')->get();

    expect($schedules)->toHaveCount(20);

    foreach ($schedules as $schedule) {
        expect($schedule->hari)->toBe(strtolower($schedule->hari))
            ->and($schedule->hari)->toBeIn(['senin', 'selasa', 'rabu', 'kamis', 'jumat'])
            ->and($schedule->jam_mulai)->toMatch('/^\d{2}:\d{2}:\d{2}$/')
            ->and($schedule->jam_selesai)->toMatch('/^\d{2}:\d{2}:\d{2}$/')
            ->and($schedule->jam_mulai < $schedule->jam_selesai)->toBeTrue();
    }

    expect(DB::table('jadwal_ajaran')->orderBy('jam_mulai')->value('jam_mulai'))->toBe('07:10:00');

    expect(DB::table('jadwal_ajaran as j')
        ->join('kelas as k', 'k.id', '=', 'j.kelas_id')
        ->where('k.nama_kelas', 'X.2')
        ->where('j.hari', 'senin')
        ->value('j.jam_mulai'))->toBe('07:10:00');
});

it('maps Koding and Informatika to their master mapel and teacher', function () {
    seedJadwalAjaran();

    $mapels = DB::table('mapel as m')
        ->join('guru as g', 'g.id', '=', 'm.guru_id')
        ->join('pengguna as p', 'p.id', '=', 'g.id')
        ->whereIn('m.kode_mapel', ['KOD', 'INF'])
        ->pluck('p.nama', 'm.kode_mapel')
        ->all();

    expect($mapels)->toEqual([
        'KOD' => 'Rina Sari, S.Kom.',
        'INF' => 'Dewi Lestari, S.Kom.',
    ]);

    $mismatchedGuru = DB::table('jadwal_ajaran as j')
        ->join('mapel as m', 'm.id', '=', 'j.mapel_id')
        ->whereColumn('j.guru_id', '!=', 'm.guru_id')
        ->count();

    expect($mismatchedGuru)->toBe(0);
});

it('is idempotent when seeded repeatedly', function () {
    seedJadwalAjaran();
    seedJadwalAjaran();

    expect(DB::table('jadwal_ajaran')->count())->toBe(20);
});
