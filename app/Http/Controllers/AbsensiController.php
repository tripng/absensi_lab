<?php

namespace App\Http\Controllers;

use App\Models\JadwalAjaran;
use App\Models\JadwalPinjaman;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;

class AbsensiController extends Controller
{
    /**
     * Base directory (absolute) for student/guest photo assets.
     * Photos are named <nisn>.jpg (siswa) or <nip>.jpg (guru) in
     * resources/img/photos/.
     */
    private function photoDir(): string
    {
        // base_path() resolves to the project root reliably; using __DIR__
        // here would climb too far past the project root.
        return base_path('resources/img/photos');
    }

    /**
     * Resolve the photo URL for a user row.
     *
     * Uses the existing foto_path when present; otherwise looks for a file
     * named <nisn>.jpg / <nip>.jpg in resources/img/photos/. Falls back to a
     * generated ui-avatars.com placeholder when no file exists so the UI never
     * shows a broken image.
     */
    private function resolvePhoto($row): string
    {
        // If the DB already carries a foto_path (e.g. an uploaded avatar), use it.
        $fotoPath = $row->foto_path ?? null;
        if ($fotoPath && (File::exists(public_path($fotoPath))
            || filter_var($fotoPath, FILTER_VALIDATE_URL))) {
            return asset($fotoPath);
        }

        // Pick the lookup key: nisn for siswa, nip for guru/tamu.
        $id = null;
        if (! empty($row->nisn)) {
            $id = $row->nisn;
        } elseif (! empty($row->nip)) {
            $id = $row->nip;
        }

        if ($id) {
            $file = $this->photoDir().'/'.$id.'.jpg';
            if (File::exists($file)) {
                // Serve through the public/ symlink so the PHP built-in
                // server (and any web server) can reach resources/img/photos/.
                return asset('img/photos/'.$id.'.jpg');
            }
        }

        // Final fallback — generated avatar from the person's name.
        $name = $row->nama ?? 'U';

        return 'https://ui-avatars.com/api/?background=4f46e5&color=fff&name='
            .urlencode($name);
    }

    /**
     * Fetch the 5 most recent scan records for a given pengguna.tipe.
     *
     * Uses the v_scan_lookup view which already joins log_akses ->
     * rfid_card -> siswa/guru, exposing nama/nisn/nip + nama_kelas.
     * Returns up to 5 rows shaped for the DetailPanel employee cards.
     */
    private function lastScansByType(string $tipe, int $limit = 5): array
    {
        // waktu_scan is a unix-epoch stored as TEXT; cast to integer
        // so ordering is chronological rather than lexicographic.
        $rows = DB::connection('mysql')->table('log_akses as la')
            ->select([
                'la.id',
                'la.uid',
                'la.lokasi_id',
                'la.jenis',
                'la.waktu_scan',
                'la.status',
                'la.keterangan',
                'v.tipe',
                'v.nama',
                'v.foto_path',
                'v.nisn',
                'v.nip',
                'v.nama_kelas',
                'v.tingkat',
                'r.uid',
                'l.nama_lokasi',
            ])
            ->join('rfid_card as r', 'r.uid', '=', 'la.uid')
            ->join('v_scan_lookup as v', 'v.uid', '=', 'r.uid')
            ->join('lokasi as l', 'l.id', '=', 'la.lokasi_id')
            ->where('v.tipe', $tipe)
            ->where('la.waktu_scan', 'REGEXP', '^[0-9]+$')
            ->orderByRaw('CAST(la.waktu_scan AS UNSIGNED) DESC')
            ->limit($limit)
            ->get();

        // Normalise each row into the shape DetailPanel expects.
        return $rows->map(function ($row) {
            $ts = $row->waktu_scan ? (int) $row->waktu_scan : null;
            $moment = $ts ? Carbon::createFromTimestamp($ts, 'Asia/Jakarta') : null;

            // jenis: masuk => Hadir (present), keluar => Keluar (absent)
            $isMasuk = ($row->jenis ?? '') === 'masuk';

            // empId: nisn for siswa, nip for tamu (keeps the card "no." meaningful)
            $empId = $row->nisn ?? '';
            if ($empId === '' && ! empty($row->nip)) {
                $empId = $row->nip;
            }

            // role: class for siswa, jabatan/tingkat for guru
            $role = '—';
            if ($row->tipe === 'siswa') {
                $role = $row->nama_kelas ?? 'Siswa';
            } else {
                $role = 'Tamu';
            }

            return [
                'name' => $row->nama ?? 'Tanpa Nama',
                'empId' => $empId,
                'role' => $role,
                'status' => $isMasuk ? 'present' : 'absent',
                'statusLabel' => $isMasuk ? 'MASUK' : 'KELUAR',
                'statusPill' => $isMasuk
                    ? 'bg-primary text-on-primary'
                    : 'bg-error text-on-error',
                'iconColor' => $isMasuk
                    ? 'text-primary'
                    : 'text-error',
                'note' => $moment
                    ? $moment->format('H:i, ').$moment->translatedFormat('l, d M Y')
                    : '-',
                'photo' => $this->resolvePhoto($row),
                'alt' => $row->nama ?? 'Foto pengguna',
            ];
        })->values()->all();
    }

    public function index()
    {
        $db = DB::connection('mysql');

        // 1. Total Absensi — log_akses row count for siswa tipe, only 'masuk' status
        $totalAbsensi = (int) $db->table('log_akses as la')
            ->join('rfid_card as r', 'r.uid', '=', 'la.uid')
            ->join('v_scan_lookup as v', 'v.uid', '=', 'r.uid')
            ->where('v.tipe', 'siswa')
            ->where('la.jenis', 'masuk')
            ->count();

        // 2. Total Masuk — log_akses with jenis='masuk' only (all tipe)
        $totalMasuk = (int) $db->table('log_akses')->where('jenis', 'masuk')->count();

        // 3. Total Keluar — log_akses with jenis='keluar'
        $totalKeluar = (int) $db->table('log_akses')->where('jenis', 'keluar')->count();

        // 4. Total Kartu Siswa — rfid_card yang pemiliknya siswa (r.nisn = siswa.nisn)
        $totalKartuSiswa = (int) $db->table('rfid_card as r')
            ->join('siswa as s', 's.nisn', '=', 'r.nisn')
            ->count();

        // 5. Total Kartu Tamu — rfid_card yang pemiliknya guru (r.nisn = guru.nip)
        $totalKartuTamu = (int) $db->table('rfid_card as r')
            ->join('guru as g', 'g.nip', '=', 'r.nisn')
            ->count();

        // 6. Log akses per tanggal — dari kolom waktu_scan (unix-epoch sebagai
        //    text), kelompokkan per hari, hitung jumlah masuk & keluar.
        $logAkses = $db->table('log_akses')
            ->selectRaw('FROM_UNIXTIME(CAST(waktu_scan AS UNSIGNED)) AS ts, jenis')
            ->whereNotNull('waktu_scan')
            ->where('waktu_scan', 'REGEXP', '^[0-9]+$')
            ->get()
            ->map(function ($row) {
                $date = $row->ts ? date('Y-m-d', (int) strtotime($row->ts)) : null;

                return [
                    'date' => $date,
                    'jenis' => $row->jenis,
                ];
            })
            ->groupBy('date')
            ->map(function ($group) {
                $masuk = $group->where('jenis', 'masuk')->count();
                $keluar = $group->where('jenis', 'keluar')->count();

                return [
                    'date' => $group->first()['date'],
                    'masuk' => (int) $masuk,
                    'keluar' => (int) $keluar,
                ];
            })
            ->values()
            ->all();

        // 7. Last 5 scans per type — drives the DetailPanel list.
        //    Default filter is siswa; tamu is the alternate tab.
        $lastScans = [
            'siswa' => $this->lastScansByType('siswa', 5),
            'tamu' => $this->lastScansByType('guru', 5),
        ];

        // 8. Jadwal lab — jadwal berulang mingguan (jadwal_ajaran) dan
        //    peminjaman insidental (jadwal_pinjaman). Relasi di-eager-load
        //    agar kalender tidak melakukan query per baris, lalu dinormalisasi
        //    ke bentuk ringkas yang dipakai frontend (issue #30).
        $recurring = JadwalAjaran::query()
            ->with([
                'kelas:id,nama_kelas',
                'mapel:id,nama_mapel,kode_mapel',
                'guru.pengguna',
                'ruangAjaran.labkom.lokasi',
            ])
            ->orderBy('hari')
            ->orderBy('jam_mulai')
            ->get()
            ->map(fn (JadwalAjaran $j) => [
                'id' => $j->id,
                'type' => 'recurring',
                'tipe_label' => 'Berulang',
                'hari' => strtolower((string) $j->hari),
                'tanggal' => null,
                'jam_mulai' => $j->jam_mulai?->format('H:i'),
                'jam_selesai' => $j->jam_selesai?->format('H:i'),
                'kelas_id' => $j->kelas_id,
                'kelas' => $j->kelas?->nama_kelas,
                'mapel_id' => $j->mapel_id,
                'mapel' => $j->mapel?->nama_mapel,
                'kode_mapel' => $j->mapel?->kode_mapel,
                'pj' => $j->guru?->pengguna?->nama,
                'ruang_ajaran_id' => $j->ruang_ajaran_id,
                'ruangan' => $j->ruangAjaran?->nama_ruangan
                    ?? $j->ruangAjaran?->labkom?->lokasi?->nama_lokasi,
                'jumlah_siswa' => $j->jumlah_siswa,
                'keterangan' => $j->keterangan,
            ])
            ->values()
            ->all();

        $pinjaman = JadwalPinjaman::query()
            ->with([
                'kelas:id,nama_kelas',
                'mapel:id,nama_mapel,kode_mapel',
                'peminjam',
                'ruangAjaran.labkom.lokasi',
            ])
            ->orderBy('tanggal')
            ->orderBy('jam_mulai')
            ->get()
            ->map(fn (JadwalPinjaman $p) => [
                'id' => $p->id,
                'type' => 'one-time',
                'tipe_label' => 'Pinjaman',
                'hari' => null,
                'tanggal' => $p->tanggal?->format('Y-m-d'),
                'jam_mulai' => $p->jam_mulai?->format('H:i'),
                'jam_selesai' => $p->jam_selesai?->format('H:i'),
                'kelas_id' => $p->kelas_id,
                'kelas' => $p->kelas?->nama_kelas,
                'mapel_id' => $p->mapel_id,
                'mapel' => $p->mapel?->nama_mapel,
                'kode_mapel' => $p->mapel?->kode_mapel,
                'pj' => $p->peminjam?->name,
                'ruang_ajaran_id' => $p->ruang_ajaran_id,
                'ruangan' => $p->ruangAjaran?->nama_ruangan
                    ?? $p->ruangAjaran?->labkom?->lokasi?->nama_lokasi,
                'jumlah_siswa' => $p->jumlah_siswa,
                'keterangan' => $p->keterangan,
            ])
            ->values()
            ->all();

        return Inertia::render('Absensi/Index', [
            'stats' => [
                'total_absensi' => $totalAbsensi,
                'total_masuk' => $totalMasuk,
                'total_keluar' => $totalKeluar,
                'total_kartu_siswa' => $totalKartuSiswa,
                'total_kartu_tamu' => $totalKartuTamu,
            ],
            'logAkses' => $logAkses,
            'lastScans' => $lastScans,
            'schedules' => [
                'recurring' => $recurring,
                'pinjaman' => $pinjaman,
            ],
        ]);
    }

    /**
     * Detail absensi + jadwal lab untuk satu tanggal (JSON).
     *
     * Dipakai modal klik-kedua di grid kalender /absensi (issue #34).
     */
    public function dayDetail(Request $request)
    {
        $date = $request->query('date'); // format YYYY-MM-DD
        if (! $date || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return response()->json(['error' => 'Invalid date format'], 400);
        }

        $db = DB::connection('mysql');

        // Parse tanggal untuk mendapatkan unix timestamp range (awal hari - akhir hari)
        $startOfDay = strtotime($date.' 00:00:00');
        $endOfDay = strtotime($date.' 23:59:59');

        // Fetch log_akses untuk tanggal ini, join dengan rfid_card, v_scan_lookup, lokasi
        // Filter: waktu_scan (unix epoch as text) dalam range hari ini
        $logs = $db->table('log_akses as la')
            ->select([
                'la.id',
                'la.uid',
                'la.lokasi_id',
                'la.jenis',
                'la.waktu_scan',
                'la.status',
                'la.keterangan',
                'v.tipe',
                'v.nama',
                'v.foto_path',
                'v.nisn',
                'v.nip',
                'v.nama_kelas',
                'v.tingkat',
                'l.nama_lokasi',
            ])
            ->join('rfid_card as r', 'r.uid', '=', 'la.uid')
            ->join('v_scan_lookup as v', 'v.uid', '=', 'r.uid')
            ->join('lokasi as l', 'l.id', '=', 'la.lokasi_id')
            ->where('v.tipe', 'siswa') // hanya siswa, bukan tamu
            ->where('la.waktu_scan', 'REGEXP', '^[0-9]+$')
            ->whereRaw('CAST(la.waktu_scan AS UNSIGNED) >= ?', [$startOfDay])
            ->whereRaw('CAST(la.waktu_scan AS UNSIGNED) <= ?', [$endOfDay])
            ->orderByRaw('CAST(la.waktu_scan AS UNSIGNED) ASC')
            ->get();

        // Pisahkan masuk dan keluar
        $masuk = [];
        $keluar = [];
        foreach ($logs as $row) {
            $ts = $row->waktu_scan ? (int) $row->waktu_scan : null;
            $moment = $ts ? Carbon::createFromTimestamp($ts, 'Asia/Jakarta') : null;

            $entry = [
                'id' => $row->id,
                'uid' => $row->uid,
                'nama' => $row->nama ?? 'Tanpa Nama',
                'nisn' => $row->nisn ?? '',
                'kelas' => $row->nama_kelas ?? 'Siswa',
                'tingkat' => $row->tingkat ?? null,
                'waktu_scan' => $moment ? $moment->format('H:i:s') : '-',
                'waktu_label' => $moment ? $moment->format('H:i') : '-',
                'jenis' => $row->jenis,
                'status' => $row->status,
                'lokasi' => $row->nama_lokasi ?? '-',
                'foto_path' => $this->resolvePhoto($row),
            ];

            if ($row->jenis === 'masuk') {
                $masuk[] = $entry;
            } else {
                $keluar[] = $entry;
            }
        }

        // Fetch jadwal lab untuk hari ini
        // Jadwal berulang: cocokkan hari (Senin-Minggu dari $date)
        $hariName = strtolower(date('l', strtotime($date))); // English day name
        $hariMap = [
            'monday' => 'senin',
            'tuesday' => 'selasa',
            'wednesday' => 'rabu',
            'thursday' => 'kamis',
            'friday' => 'jumat',
            'saturday' => 'sabtu',
            'sunday' => 'minggu',
        ];
        $hari = $hariMap[$hariName] ?? null;

        $recurring = [];
        if ($hari) {
            $recurring = JadwalAjaran::query()
                ->with([
                    'kelas:id,nama_kelas',
                    'mapel:id,nama_mapel,kode_mapel',
                    'guru.pengguna',
                    'ruangAjaran.labkom.lokasi',
                ])
                ->where('hari', $hari)
                ->orderBy('jam_mulai')
                ->get()
                ->map(fn (JadwalAjaran $j) => [
                    'id' => $j->id,
                    'type' => 'recurring',
                    'tipe_label' => 'Berulang',
                    'jam_mulai' => $j->jam_mulai?->format('H:i'),
                    'jam_selesai' => $j->jam_selesai?->format('H:i'),
                    'kelas' => $j->kelas?->nama_kelas,
                    'mapel' => $j->mapel?->nama_mapel,
                    'kode_mapel' => $j->mapel?->kode_mapel,
                    'pj' => $j->guru?->pengguna?->nama,
                    'ruangan' => $j->ruangAjaran?->nama_ruangan
                        ?? $j->ruangAjaran?->labkom?->lokasi?->nama_lokasi,
                    'jumlah_siswa' => $j->jumlah_siswa,
                    'keterangan' => $j->keterangan,
                ])
                ->all();
        }

        // Jadwal pinjaman: cocokkan tanggal
        $pinjaman = JadwalPinjaman::query()
            ->with([
                'kelas:id,nama_kelas',
                'mapel:id,nama_mapel,kode_mapel',
                'peminjam',
                'ruangAjaran.labkom.lokasi',
            ])
            ->whereDate('tanggal', $date)
            ->orderBy('jam_mulai')
            ->get()
            ->map(fn (JadwalPinjaman $p) => [
                'id' => $p->id,
                'type' => 'one-time',
                'tipe_label' => 'Pinjaman',
                'jam_mulai' => $p->jam_mulai?->format('H:i'),
                'jam_selesai' => $p->jam_selesai?->format('H:i'),
                'kelas' => $p->kelas?->nama_kelas,
                'mapel' => $p->mapel?->nama_mapel,
                'kode_mapel' => $p->mapel?->kode_mapel,
                'pj' => $p->peminjam?->name,
                'ruangan' => $p->ruangAjaran?->nama_ruangan
                    ?? $p->ruangAjaran?->labkom?->lokasi?->nama_lokasi,
                'jumlah_siswa' => $p->jumlah_siswa,
                'keterangan' => $p->keterangan,
            ])
            ->all();

        $schedules = array_merge($recurring, $pinjaman);

        return response()->json([
            'date' => $date,
            'masuk' => $masuk,
            'keluar' => $keluar,
            'schedules' => $schedules,
        ]);
    }
}
