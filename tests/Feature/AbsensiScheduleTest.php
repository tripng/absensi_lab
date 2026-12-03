<?php

use App\Models\JadwalAjaran;
use App\Models\JadwalPinjaman;
use App\Models\User;
use Database\Seeders\MasterTablesSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->artisan('db:seed', ['--class' => MasterTablesSeeder::class]);
});

it('exposes normalized recurring and one-time schedules on the absensi page', function () {
    $kelasId = (int) DB::table('kelas')->orderBy('id')->value('id');
    $mapel = DB::table('mapel')->where('kode_mapel', 'PDP')->first();
    $ruangId = (int) DB::table('ruang_ajaran')->value('id');
    $guruNama = DB::table('pengguna')->where('id', $mapel->guru_id)->value('nama');
    $user = User::factory()->create(['name' => 'Peminjam Jadwal']);

    // Sengaja disimpan tidak berurutan untuk memastikan query mengurutkan.
    $late = JadwalAjaran::query()->create([
        'hari' => 'senin',
        'jam_mulai' => '10:00',
        'jam_selesai' => '11:30',
        'mapel_id' => $mapel->id,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'guru_id' => $mapel->guru_id,
        'jumlah_siswa' => 30,
        'keterangan' => 'Sesi kedua',
    ]);

    $early = JadwalAjaran::query()->create([
        'hari' => 'senin',
        'jam_mulai' => '07:00',
        'jam_selesai' => '08:30',
        'mapel_id' => $mapel->id,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'guru_id' => $mapel->guru_id,
        'jumlah_siswa' => 28,
        'keterangan' => 'Sesi pertama',
    ]);

    $december = JadwalPinjaman::query()->create([
        'mapel_id' => $mapel->id,
        'peminjam_user_id' => $user->id,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'tanggal' => '2026-12-01',
        'jam_mulai' => '09:00',
        'jam_selesai' => '10:00',
        'keterangan' => 'Pinjam Desember',
    ]);

    $november = JadwalPinjaman::query()->create([
        'mapel_id' => $mapel->id,
        'peminjam_user_id' => $user->id,
        'ruang_ajaran_id' => $ruangId,
        'kelas_id' => $kelasId,
        'tanggal' => '2026-11-20',
        'jam_mulai' => '13:00',
        'jam_selesai' => '14:00',
        'keterangan' => 'Pinjam November',
    ]);

    $kelasNama = DB::table('kelas')->where('id', $kelasId)->value('nama_kelas');

    $this->get('/absensi')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Absensi/Index')
            ->has('schedules.recurring', 2)
            ->where('schedules.recurring.0.id', $early->id)
            ->where('schedules.recurring.0.type', 'recurring')
            ->where('schedules.recurring.0.tipe_label', 'Berulang')
            ->where('schedules.recurring.0.hari', 'senin')
            ->where('schedules.recurring.0.tanggal', null)
            ->where('schedules.recurring.0.jam_mulai', '07:00')
            ->where('schedules.recurring.0.jam_selesai', '08:30')
            ->where('schedules.recurring.0.kelas', $kelasNama)
            ->where('schedules.recurring.0.kelas_id', $kelasId)
            ->where('schedules.recurring.0.mapel', 'Pemrograman Dasar')
            ->where('schedules.recurring.0.kode_mapel', 'PDP')
            ->where('schedules.recurring.0.pj', $guruNama)
            ->where('schedules.recurring.0.ruangan', 'Labkom 1')
            ->where('schedules.recurring.0.jumlah_siswa', 28)
            ->where('schedules.recurring.0.keterangan', 'Sesi pertama')
            ->where('schedules.recurring.1.id', $late->id)
            ->where('schedules.recurring.1.jam_mulai', '10:00')
            ->has('schedules.pinjaman', 2)
            ->where('schedules.pinjaman.0.id', $november->id)
            ->where('schedules.pinjaman.0.type', 'one-time')
            ->where('schedules.pinjaman.0.tipe_label', 'Pinjaman')
            ->where('schedules.pinjaman.0.hari', null)
            ->where('schedules.pinjaman.0.tanggal', '2026-11-20')
            ->where('schedules.pinjaman.0.jam_mulai', '13:00')
            ->where('schedules.pinjaman.0.jam_selesai', '14:00')
            ->where('schedules.pinjaman.0.kelas', $kelasNama)
            ->where('schedules.pinjaman.0.mapel', 'Pemrograman Dasar')
            ->where('schedules.pinjaman.0.pj', 'Peminjam Jadwal')
            ->where('schedules.pinjaman.0.ruangan', 'Labkom 1')
            ->where('schedules.pinjaman.1.id', $december->id)
            ->where('schedules.pinjaman.1.tanggal', '2026-12-01'));
});

it('returns empty schedule collections when no schedules exist', function () {
    $this->get('/absensi')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Absensi/Index')
            ->has('schedules.recurring', 0)
            ->has('schedules.pinjaman', 0));
});
