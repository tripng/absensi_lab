<?php

namespace App\Services;

use App\Models\Guru;
use App\Models\JadwalAjaran;
use App\Models\JadwalPinjaman;
use App\Models\Mapel;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic Schedule Matcher (issue #26, Fase 1).
 *
 * Menghubungkan baris `log_akses` dengan jadwal lab aktif tanpa mengubah skema
 * database. Pencocokan dilakukan saat runtime dengan urutan prioritas:
 *
 *   1. `jadwal_pinjaman` — jadwal insidental, dicocokkan lewat `tanggal` scan.
 *   2. `jadwal_ajaran`   — jadwal reguler mingguan, dicocokkan lewat nama hari.
 *
 * Sebuah scan dianggap valid bila memenuhi tiga dimensi:
 *
 *   - Siapa : hanya `pengguna.tipe = 'siswa'` dan `siswa.kelas_id` sama dengan
 *             `jadwal.kelas_id`.
 *   - Di mana: `log_akses.lokasi_id` harus sama dengan `labkom.lokasi_id` dari
 *             `ruang_ajaran` yang dipakai jadwal (`ruang_ajaran.labkom_id`).
 *             Bila ruangan diinput manual tanpa `labkom_id` (issue #28), reader
 *             dianggap cocok ketika lokasi reader berjenis `lab` dan namanya
 *             mirip ("Labkom" ↔ "Labkomputer"), atau ketika sistem hanya punya
 *             satu lokasi lab sehingga lokasi tersebut menjadi lab default.
 *   - Kapan : waktu scan berada dalam rentang jam pelajaran dengan toleransi
 *             60 menit sebelum `jam_mulai` (antisipasi kedatangan awal) dan
 *             30 menit setelah `jam_selesai`.
 *
 * `matchOne()` dan `matchBatch()` sama-sama memakai eager-loading jadwal,
 * ruangan, labkom, mapel, dan guru sehingga aman dipakai untuk tabel berpaginasi
 * tanpa masalah N+1.
 *
 * Nama mata pelajaran diselesaikan bertingkat (issue #27): mapel formal pada
 * jadwal → mapel pertama milik guru PJ → teks `keterangan` jadwal → label
 * sumber jadwal ("Jadwal Lab Reguler"/"Peminjaman Lab"). Dengan begitu baris
 * yang cocok selalu punya teks informatif meskipun `mapel_id` NULL.
 *
 * Sejak issue #32, `jadwal_pinjaman` berhak mutlak atas ruangan/kelas yang
 * dipinjam pada tanggal tertentu. Jadwal `jadwal_ajaran` yang tumpang tindih
 * waktu dengan pinjaman di ruangan atau kelas yang sama disupresi secara
 * dinamis (tanpa menghapus baris database), dan pinjaman umum (`kelas_id`
 * NULL) dapat mencocokkan siswa mana pun yang scan di ruangan tersebut.
 * Penanggung jawab pinjaman tanpa guru mapel memakai nama akun peminjam.
 */
class AttendanceScheduleMatcher
{
    /**
     * Toleransi waktu (menit) sebelum jam mulai. Sejak issue #28 dinaikkan
     * menjadi 60 menit agar siswa yang datang lebih awal tetap terhubung ke
     * jadwal yang akan dimulai.
     */
    public const ENTRY_BUFFER_MINUTES = 60;

    /**
     * Toleransi waktu (menit) setelah jam selesai.
     */
    public const EXIT_BUFFER_MINUTES = 30;

    /**
     * Zona waktu yang dipakai untuk menafsirkan epoch `waktu_scan` dan jam
     * pelajaran. Mengikuti tampilan absensi yang sudah ada.
     */
    public const TIMEZONE = 'Asia/Jakarta';

    /**
     * Nama hari Carbon (0 = Minggu) → nilai enum `jadwal_ajaran.hari`.
     *
     * @var array<int, string>
     */
    private const HARI = [
        0 => 'minggu',
        1 => 'senin',
        2 => 'selasa',
        3 => 'rabu',
        4 => 'kamis',
        5 => 'jumat',
        6 => 'sabtu',
    ];

    /**
     * Cocokkan satu baris scan dengan jadwal aktif.
     *
     * Scan dapat berupa array atau objek (mis. model `LogAkses`) dengan kunci:
     * `uid`, `lokasi_id`, `waktu_scan`, dan opsional `tipe`, `kelas_id`.
     * Bila `tipe`/`kelas_id` tidak tersedia, service akan melengkapinya dari
     * view `v_scan_lookup` berdasarkan `uid`.
     *
     * @return array<string, mixed>|null Null bila scan bukan siswa atau tidak
     *                                   ada jadwal yang cocok.
     */
    public function matchOne(array|object $scan): ?array
    {
        $results = $this->matchBatch([$scan]);

        return $results[0] ?? null;
    }

    /**
     * Cocokkan sekumpulan scan sekaligus dengan eager-loading jadwal.
     *
     * Kunci (key) array masukan dipertahankan pada hasil, sehingga pemanggil
     * dapat memetakan hasil kembali ke baris aslinya. Nilai `null` menandakan
     * scan tidak memperoleh jadwal (bukan siswa, di luar buffer, beda kelas,
     * atau beda lokasi reader).
     *
     * @param  iterable<int|string, array|object>  $scans
     * @return array<int|string, array<string, mixed>|null>
     */
    public function matchBatch(iterable $scans): array
    {
        $normalized = [];

        foreach ($scans as $key => $scan) {
            $normalized[$key] = $this->normalizeScan($scan);
        }

        if ($normalized === []) {
            return [];
        }

        $this->hydrateIdentities($normalized);

        $results = [];
        $eligible = [];

        foreach ($normalized as $key => $scan) {
            $eligible[$key] = $scan['tipe'] === 'siswa'
                && $scan['kelas_id'] !== null
                && $scan['lokasi_id'] !== null
                && $scan['date'] !== null
                && $scan['minutes'] !== null;

            if (! $eligible[$key]) {
                $results[$key] = null;
            }
        }

        $eligibleScans = array_filter(
            $normalized,
            fn (string|int $key) => $eligible[$key],
            ARRAY_FILTER_USE_KEY
        );

        if ($eligibleScans === []) {
            return $results;
        }

        [$pinjamanByDate, $ajaranBySlot] = $this->loadSchedules($eligibleScans);
        $labLocations = $this->loadLabLocations();

        foreach ($eligibleScans as $key => $scan) {
            $results[$key] = $this->matchScan($scan, $pinjamanByDate, $ajaranBySlot, $labLocations);
        }

        return $results;
    }

    /**
     * Normalisasi satu baris scan menjadi struktur internal.
     *
     * @return array<string, mixed>
     */
    private function normalizeScan(array|object $scan): array
    {
        $get = static function (string $key) use ($scan) {
            if (is_array($scan)) {
                return $scan[$key] ?? null;
            }

            return $scan->{$key} ?? null;
        };

        $waktuScan = $get('waktu_scan');
        $moment = $this->toMoment($waktuScan);

        $lokasiId = $get('lokasi_id');
        $kelasId = $get('kelas_id');
        $tipe = $get('tipe');

        return [
            'uid' => $get('uid'),
            'lokasi_id' => is_numeric($lokasiId) ? (int) $lokasiId : null,
            'kelas_id' => is_numeric($kelasId) ? (int) $kelasId : null,
            'tipe' => is_string($tipe) && $tipe !== '' ? $tipe : null,
            'waktu_scan' => $waktuScan,
            'date' => $moment?->format('Y-m-d'),
            'day' => $moment ? self::HARI[$moment->dayOfWeek] : null,
            'minutes' => $moment ? ($moment->hour * 60) + $moment->minute : null,
        ];
    }

    /**
     * Ubah nilai `waktu_scan` menjadi CarbonImmutable di zona waktu aplikasi.
     *
     * Mendukung epoch numerik (format utama API scanner) dan string tanggal
     * `Y-m-d H:i:s` (mis. hasil konversi controller) agar service tetap bisa
     * dipakai di kedua titik integrasi.
     */
    private function toMoment(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone(self::TIMEZONE);
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return CarbonImmutable::createFromTimestamp((int) $value, self::TIMEZONE);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, self::TIMEZONE);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Lengkapi `tipe` dan `kelas_id` dari `v_scan_lookup` dalam satu query.
     *
     * @param  array<int|string, array<string, mixed>>  $scans
     */
    private function hydrateIdentities(array &$scans): void
    {
        $uids = [];

        foreach ($scans as $scan) {
            $needsLookup = $scan['uid'] !== null
                && ($scan['tipe'] === null
                    || ($scan['tipe'] === 'siswa' && $scan['kelas_id'] === null));

            if ($needsLookup) {
                $uids[(string) $scan['uid']] = true;
            }
        }

        if ($uids === []) {
            return;
        }

        /** @var Collection<string, object> $lookup */
        $lookup = DB::table('v_scan_lookup')
            ->whereIn('uid', array_keys($uids))
            ->get(['uid', 'tipe', 'kelas_id'])
            ->keyBy('uid');

        foreach ($scans as $index => $scan) {
            if ($scan['uid'] === null) {
                continue;
            }

            $row = $lookup->get((string) $scan['uid']);

            if ($row === null) {
                continue;
            }

            if ($scans[$index]['tipe'] === null) {
                $scans[$index]['tipe'] = $row->tipe;
            }

            if ($scans[$index]['kelas_id'] === null && $row->tipe === 'siswa') {
                $scans[$index]['kelas_id'] = is_numeric($row->kelas_id)
                    ? (int) $row->kelas_id
                    : null;
            }
        }
    }

    /**
     * Muat seluruh jadwal relevan untuk rentang tanggal & hari pada batch.
     *
     * `jadwal_pinjaman` dikelompokkan per tanggal saja agar pinjaman umum
     * (`kelas_id` NULL) tetap dapat menjadi kandidat untuk kelas mana pun.
     *
     * @param  array<int|string, array<string, mixed>>  $scans
     * @return array{0: Collection<string, Collection<int, JadwalPinjaman>>, 1: Collection<string, Collection<int, JadwalAjaran>>}
     */
    private function loadSchedules(array $scans): array
    {
        $dates = array_values(array_unique(array_column($scans, 'date')));
        $days = array_values(array_unique(array_column($scans, 'day')));

        $pinjaman = JadwalPinjaman::query()
            ->with(['mapel.guru.pengguna', 'peminjam', 'ruangAjaran.labkom'])
            ->whereBetween('tanggal', [min($dates), max($dates)])
            ->get()
            ->groupBy(fn (JadwalPinjaman $jadwal) => $this->pinjamanSlot($jadwal));

        $ajaran = JadwalAjaran::query()
            ->with(['mapel.guru.pengguna', 'guru.pengguna', 'guru.mapel', 'ruangAjaran.labkom'])
            ->whereIn('hari', $days)
            ->get()
            ->groupBy(fn (JadwalAjaran $jadwal) => $this->ajaranSlot($jadwal));

        return [$pinjaman, $ajaran];
    }

    /**
     * Kunci grup jadwal pinjaman: tanggal scan (`Y-m-d`).
     */
    private function pinjamanSlot(JadwalPinjaman $jadwal): string
    {
        return (string) $jadwal->getRawOriginal('tanggal');
    }

    /**
     * Kunci grup jadwal ajaran: `hari|kelas_id`.
     */
    private function ajaranSlot(JadwalAjaran $jadwal): string
    {
        return (string) $jadwal->getRawOriginal('hari').'|'.(int) $jadwal->kelas_id;
    }

    /**
     * Muat semua lokasi berjenis `lab` untuk resolusi ruangan manual.
     *
     * Hasil dipakai dua arah: mencocokkan nama lokasi reader dengan nama
     * `ruang_ajaran`, dan mengetahui apakah sistem hanya memiliki satu lokasi
     * lab (sehingga layak dijadikan lab default).
     *
     * @return Collection<int, object>
     */
    private function loadLabLocations(): Collection
    {
        return DB::table('lokasi')
            ->where('jenis', 'lab')
            ->get(['id', 'nama_lokasi'])
            ->keyBy('id');
    }

    /**
     * Cari jadwal terbaik: pinjaman lebih dulu, lalu reguler.
     *
     * Pinjaman dievaluasi tanpa melihat `kelas_id` selama pinjaman berlaku
     * untuk kelas siswa (atau pinjaman umum). Jadwal reguler yang bertabrakan
     * dengan pinjaman pada tanggal scan disupresi sebelum pencocokan, sehingga
     * siswa dari kelas pemilik jadwal reguler tidak memperoleh jadwal palsu
     * saat ruangannya sedang dipinjam kelas lain.
     *
     * @param  array<string, mixed>  $scan
     * @param  Collection<string, Collection<int, JadwalPinjaman>>  $pinjamanByDate
     * @param  Collection<string, Collection<int, JadwalAjaran>>  $ajaranBySlot
     * @param  Collection<int, object>  $labLocations
     * @return array<string, mixed>|null
     */
    private function matchScan(
        array $scan,
        Collection $pinjamanByDate,
        Collection $ajaranBySlot,
        Collection $labLocations
    ): ?array {
        $pinjamanHariIni = $pinjamanByDate->get($scan['date'], collect());

        $pinjaman = $pinjamanHariIni->filter(
            fn (JadwalPinjaman $jadwal) => $jadwal->kelas_id === null
                || (int) $jadwal->kelas_id === $scan['kelas_id']
        );

        $best = $this->bestCandidate($pinjaman, $scan, $labLocations);

        if ($best !== null) {
            return $this->formatResult('pinjaman', $best, $scan);
        }

        $ajaran = $ajaranBySlot
            ->get($scan['day'].'|'.$scan['kelas_id'], collect())
            ->reject(fn (JadwalAjaran $jadwal) => $this->isSuppressed($jadwal, $pinjamanHariIni));

        $best = $this->bestCandidate($ajaran, $scan, $labLocations);

        if ($best !== null) {
            return $this->formatResult('ajaran', $best, $scan);
        }

        return null;
    }

    /**
     * Apakah jadwal reguler kalah prioritas dari pinjaman pada tanggal yang sama.
     *
     * Supresi berlaku bila rentang waktu kedua jadwal tumpang tindih dan
     * keduanya memakai ruangan/labkom yang sama ATAU ditujukan untuk kelas
     * yang sama.
     *
     * @param  Collection<int, JadwalPinjaman>  $pinjaman
     */
    private function isSuppressed(JadwalAjaran $ajaran, Collection $pinjaman): bool
    {
        foreach ($pinjaman as $jadwal) {
            if (! $this->sharesRoomOrClass($jadwal, $ajaran)) {
                continue;
            }

            if ($this->timeOverlaps($jadwal, $ajaran)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apakah dua jadwal memakai ruangan yang sama atau kelas yang sama.
     */
    private function sharesRoomOrClass(
        JadwalPinjaman|JadwalAjaran $left,
        JadwalPinjaman|JadwalAjaran $right
    ): bool {
        if ($left->kelas_id !== null
            && $right->kelas_id !== null
            && (int) $left->kelas_id === (int) $right->kelas_id) {
            return true;
        }

        $leftRuang = $left->ruang_ajaran_id;
        $rightRuang = $right->ruang_ajaran_id;

        if ($leftRuang !== null
            && $rightRuang !== null
            && (int) $leftRuang === (int) $rightRuang) {
            return true;
        }

        $leftLabkom = $left->ruangAjaran?->labkom_id;
        $rightLabkom = $right->ruangAjaran?->labkom_id;

        return $leftLabkom !== null
            && $rightLabkom !== null
            && (int) $leftLabkom === (int) $rightLabkom;
    }

    /**
     * Apakah rentang waktu dua jadwal saling tumpang tindih.
     */
    private function timeOverlaps(
        JadwalPinjaman|JadwalAjaran $left,
        JadwalPinjaman|JadwalAjaran $right
    ): bool {
        $leftMulai = $this->toMinutes($left->getRawOriginal('jam_mulai'));
        $leftSelesai = $this->toMinutes($left->getRawOriginal('jam_selesai'));
        $rightMulai = $this->toMinutes($right->getRawOriginal('jam_mulai'));
        $rightSelesai = $this->toMinutes($right->getRawOriginal('jam_selesai'));

        if ($leftMulai === null || $leftSelesai === null
            || $rightMulai === null || $rightSelesai === null) {
            return false;
        }

        return $leftMulai < $rightSelesai && $leftSelesai > $rightMulai;
    }

    /**
     * Pilih kandidat jadwal yang lolos validasi ruangan + buffer waktu.
     *
     * Bila lebih dari satu jadwal cocok (mis. dua jam pelajaran berurutan),
     * dipilih yang paling dekat dengan waktu scan; bila jaraknya sama, jadwal
     * yang paling baru dimulai diutamakan.
     *
     * @param  Collection<int, JadwalPinjaman|JadwalAjaran>  $schedules
     * @param  array<string, mixed>  $scan
     * @param  Collection<int, object>  $labLocations
     * @return array{jadwal: JadwalPinjaman|JadwalAjaran, within: bool, distance: int, mulai: int}|null
     */
    private function bestCandidate(Collection $schedules, array $scan, Collection $labLocations): ?array
    {
        $best = null;

        foreach ($schedules as $jadwal) {
            if (! $this->matchesReaderLocation($jadwal, $scan, $labLocations)) {
                continue;
            }

            $mulai = $this->toMinutes($jadwal->getRawOriginal('jam_mulai'));
            $selesai = $this->toMinutes($jadwal->getRawOriginal('jam_selesai'));

            if ($mulai === null || $selesai === null || $mulai > $selesai) {
                continue;
            }

            $menitScan = $scan['minutes'];

            if ($menitScan < $mulai - self::ENTRY_BUFFER_MINUTES
                || $menitScan > $selesai + self::EXIT_BUFFER_MINUTES) {
                continue;
            }

            $within = $menitScan >= $mulai && $menitScan <= $selesai;
            $distance = $within
                ? 0
                : min(abs($menitScan - $mulai), abs($menitScan - $selesai));

            $candidate = [
                'jadwal' => $jadwal,
                'within' => $within,
                'distance' => $distance,
                'mulai' => $mulai,
            ];

            if ($best === null || $this->isBetter($candidate, $best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Tentukan apakah lokasi reader pada scan cocok dengan ruangan jadwal.
     *
     * Jalur utama tetap `ruang_ajaran.labkom_id → labkom.lokasi_id`. Untuk
     * ruangan yang diinput manual (`labkom_id` NULL, issue #28), dipakai
     * fallback: reader harus berjenis `lab` dan namanya mirip dengan nama
     * ruangan, atau reader menjadi lab default bila hanya ada satu lokasi lab.
     *
     * @param  array<string, mixed>  $scan
     * @param  Collection<int, object>  $labLocations
     */
    private function matchesReaderLocation(
        JadwalPinjaman|JadwalAjaran $jadwal,
        array $scan,
        Collection $labLocations
    ): bool {
        $ruang = $jadwal->ruangAjaran;

        if ($ruang === null) {
            return false;
        }

        $lokasiLabkom = $ruang->labkom?->lokasi_id;

        if ($lokasiLabkom !== null) {
            return (int) $lokasiLabkom === $scan['lokasi_id'];
        }

        $reader = $labLocations->get($scan['lokasi_id']);

        if ($reader === null) {
            return false;
        }

        if ($this->namesOverlap($reader->nama_lokasi, $ruang->nama_ruangan)) {
            return true;
        }

        return $labLocations->count() === 1;
    }

    /**
     * Bandingkan dua nama secara case-insensitive dengan substring dua arah.
     *
     * Contoh: "Labkom" cocok dengan "Labkomputer".
     */
    private function namesOverlap(?string $left, ?string $right): bool
    {
        $left = mb_strtolower(trim((string) $left));
        $right = mb_strtolower(trim((string) $right));

        if ($left === '' || $right === '') {
            return false;
        }

        return str_contains($left, $right) || str_contains($right, $left);
    }

    /**
     * @param  array{jadwal: mixed, within: bool, distance: int, mulai: int}  $candidate
     * @param  array{jadwal: mixed, within: bool, distance: int, mulai: int}  $current
     */
    private function isBetter(array $candidate, array $current): bool
    {
        if ($candidate['distance'] !== $current['distance']) {
            return $candidate['distance'] < $current['distance'];
        }

        if ($candidate['within'] !== $current['within']) {
            return $candidate['within'];
        }

        if ($candidate['mulai'] !== $current['mulai']) {
            return $candidate['mulai'] > $current['mulai'];
        }

        return $candidate['jadwal']->getKey() < $current['jadwal']->getKey();
    }

    /**
     * Susun hasil pencocokan yang siap disematkan ke response web/API.
     *
     * @param  'pinjaman'|'ajaran'  $source
     * @param  array{jadwal: JadwalPinjaman|JadwalAjaran, within: bool, distance: int, mulai: int}  $candidate
     * @param  array<string, mixed>  $scan
     * @return array<string, mixed>
     */
    private function formatResult(string $source, array $candidate, array $scan): array
    {
        $jadwal = $candidate['jadwal'];
        $mapel = $jadwal->mapel;

        $guru = $source === 'ajaran'
            ? ($jadwal->guru ?? $mapel?->guru)
            : $mapel?->guru;

        $guruNama = $guru?->pengguna?->nama;

        // Pinjaman tidak selalu punya mapel/guru formal; akun peminjam menjadi
        // penanggung jawab yang ditampilkan (issue #32).
        if ($guruNama === null && $source === 'pinjaman' && $jadwal instanceof JadwalPinjaman) {
            $guruNama = $jadwal->peminjam?->name;
        }

        return [
            'jenis_jadwal' => $source,
            'jadwal_id' => (int) $jadwal->getKey(),
            'mapel_id' => $mapel?->id !== null ? (int) $mapel->id : null,
            'mapel' => $this->resolveMapelName($jadwal, $mapel, $guru, $source),
            'guru_id' => $guru?->id !== null ? (int) $guru->id : null,
            'guru' => $guruNama,
            'kelas_id' => (int) $jadwal->kelas_id,
            'ruang_ajaran_id' => $jadwal->ruang_ajaran_id !== null
                ? (int) $jadwal->ruang_ajaran_id
                : null,
            'tanggal' => $scan['date'],
            'jam_mulai' => $this->formatMinutes($this->toMinutes($jadwal->getRawOriginal('jam_mulai'))),
            'jam_selesai' => $this->formatMinutes($this->toMinutes($jadwal->getRawOriginal('jam_selesai'))),
            'dalam_buffer' => $candidate['within'],
        ];
    }

    /**
     * Tentukan nama mata pelajaran yang ditampilkan untuk sebuah jadwal.
     *
     * Urutan fallback (issue #27 §2.2):
     *   1. `mapel_id` eksplisit → `mapel.nama_mapel`;
     *   2. mapel pertama milik guru PJ jadwal (bila `mapel_id` NULL);
     *   3. teks `keterangan` jadwal (tujuan/alasan pemakaian lab);
     *   4. label sumber jadwal sebagai penanda informatif terakhir.
     *
     * @param  'pinjaman'|'ajaran'  $source
     */
    private function resolveMapelName(
        JadwalPinjaman|JadwalAjaran $jadwal,
        ?Mapel $mapel,
        ?Guru $guru,
        string $source
    ): string {
        if ($mapel?->nama_mapel !== null && trim($mapel->nama_mapel) !== '') {
            return $mapel->nama_mapel;
        }

        $mapelGuru = $guru?->mapel?->sortBy('id')->first();

        if ($mapelGuru?->nama_mapel !== null && trim($mapelGuru->nama_mapel) !== '') {
            return $mapelGuru->nama_mapel;
        }

        $keterangan = $jadwal->keterangan;

        if (is_string($keterangan) && trim($keterangan) !== '') {
            return trim($keterangan);
        }

        return $source === 'pinjaman' ? 'Peminjaman Lab' : 'Jadwal Lab Reguler';
    }

    /**
     * Ubah `HH:MM[:SS]` menjadi jumlah menit sejak tengah malam.
     */
    private function toMinutes(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return ((int) $value->format('H') * 60) + (int) $value->format('i');
        }

        if (! is_string($value) || preg_match('/^(\d{1,2}):(\d{2})/', $value, $matches) !== 1) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];

        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return ($hours * 60) + $minutes;
    }

    /**
     * Ubah jumlah menit menjadi format `HH:MM`.
     */
    private function formatMinutes(?int $minutes): ?string
    {
        if ($minutes === null) {
            return null;
        }

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
