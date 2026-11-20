<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seed jadwal pelajaran berulang (jadwal_ajaran) dari berkas `jadwal.csv`
 * di root proyek.
 *
 * Sumber: issue #31. Keputusan yang dikunci:
 *   - Mapel `Koding` (KOD, praktik, PJ Rina Sari) dan `Informatika`
 *     (INF, wajib, PJ Dewi Lestari) dibuat bila belum ada.
 *   - Seluruh jadwal dikaitkan ke ruang_ajaran default `Labkom 1`.
 *   - Hari dinormalisasi ke lowercase, waktu `7.10` → `07:10:00`.
 *   - Idempoten via updateOrInsert pada
 *     (hari, jam_mulai, kelas_id, ruang_ajaran_id).
 */
class JadwalAjaranSeeder extends Seeder
{
    /**
     * Definisi master mapel yang dipakai jadwal.csv.
     *
     * @var array<string, array{kode: string, nama: string, kelompok: string, guru: string}>
     */
    protected array $mapelDefinitions = [
        'Koding' => [
            'kode' => 'KOD',
            'nama' => 'Koding',
            'kelompok' => 'praktik',
            'guru' => 'Rina Sari, S.Kom.',
        ],
        'Informatika' => [
            'kode' => 'INF',
            'nama' => 'Informatika',
            'kelompok' => 'wajib',
            'guru' => 'Dewi Lestari, S.Kom.',
        ],
    ];

    public function run(): void
    {
        $path = base_path('jadwal.csv');

        if (! is_file($path)) {
            throw new RuntimeException("Berkas jadwal tidak ditemukan: {$path}");
        }

        DB::transaction(function () use ($path) {
            $mapelIds = $this->ensureMapels();

            $ruangId = DB::table('ruang_ajaran')
                ->where('nama_ruangan', 'Labkom 1')
                ->value('id');

            if (! $ruangId) {
                $ruangId = DB::table('ruang_ajaran')->orderBy('id')->value('id');
            }

            if (! $ruangId) {
                throw new RuntimeException('Tidak ada ruang_ajaran yang dapat dipakai sebagai ruang default.');
            }

            $kelasIds = DB::table('kelas')->pluck('id', 'nama_kelas')->all();

            $handle = fopen($path, 'r');

            if ($handle === false) {
                throw new RuntimeException("Berkas jadwal tidak dapat dibaca: {$path}");
            }

            try {
                $header = fgetcsv($handle, 0, ',', '"', '');

                if ($header === false) {
                    throw new RuntimeException('Berkas jadwal kosong.');
                }

                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    if ($row === [null] || count($row) < 5) {
                        continue;
                    }

                    [$mapelNama, $kelasNama, $hari, $jamMulai, $jamSelesai] = array_map('trim', $row);

                    if ($mapelNama === '' || $kelasNama === '' || $hari === '') {
                        continue;
                    }

                    if (! isset($this->mapelDefinitions[$mapelNama])) {
                        throw new RuntimeException("Mapel tidak dikenal pada jadwal.csv: {$mapelNama}");
                    }

                    if (! isset($kelasIds[$kelasNama])) {
                        throw new RuntimeException("Kelas tidak dikenal pada jadwal.csv: {$kelasNama}");
                    }

                    $mapel = $this->mapelDefinitions[$mapelNama];
                    $mapelId = $mapelIds[$mapelNama];

                    DB::table('jadwal_ajaran')->updateOrInsert(
                        [
                            'hari' => strtolower($hari),
                            'jam_mulai' => $this->normalizeTime($jamMulai),
                            'kelas_id' => $kelasIds[$kelasNama],
                            'ruang_ajaran_id' => $ruangId,
                        ],
                        [
                            'jam_selesai' => $this->normalizeTime($jamSelesai),
                            'mapel_id' => $mapelId,
                            'guru_id' => $this->guruId($mapel['guru']),
                            'updated_at' => now(),
                            'created_at' => now(),
                        ],
                    );
                }
            } finally {
                fclose($handle);
            }
        });
    }

    /**
     * Pastikan master mapel Koding & Informatika beserta guru PJ-nya ada.
     *
     * @return array<string, int> mapel nama → id
     */
    protected function ensureMapels(): array
    {
        $ids = [];

        foreach ($this->mapelDefinitions as $nama => $mapel) {
            DB::table('mapel')->updateOrInsert(
                ['kode_mapel' => $mapel['kode']],
                [
                    'nama_mapel' => $mapel['nama'],
                    'kelompok' => $mapel['kelompok'],
                    'guru_id' => $this->guruId($mapel['guru']),
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );

            $ids[$nama] = (int) DB::table('mapel')
                ->where('kode_mapel', $mapel['kode'])
                ->value('id');
        }

        return $ids;
    }

    /**
     * Cari guru.id berdasarkan nama pada tabel pengguna.
     */
    protected function guruId(string $nama): int
    {
        $id = DB::table('guru')
            ->join('pengguna', 'pengguna.id', '=', 'guru.id')
            ->where('pengguna.nama', $nama)
            ->value('guru.id');

        if (! $id) {
            throw new RuntimeException("Guru tidak ditemukan di master data: {$nama}");
        }

        return (int) $id;
    }

    /**
     * Ubah `7.10` / `07:10` menjadi `07:10:00`.
     */
    protected function normalizeTime(string $value): string
    {
        $parts = preg_split('/[.:]/', trim($value));

        if ($parts === false || count($parts) !== 2
            || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
            throw new RuntimeException("Format waktu tidak valid pada jadwal.csv: {$value}");
        }

        return sprintf('%02d:%02d:00', (int) $parts[0], (int) $parts[1]);
    }
}
