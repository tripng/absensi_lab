<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Guru;
use App\Models\JadwalAjaran;
use App\Models\JadwalPinjaman;
use App\Models\Kelas;
use App\Models\Labkom;
use App\Models\LogAkses;
use App\Models\Lokasi;
use App\Models\Mapel;
use App\Models\Pengguna;
use App\Models\RfidCard;
use App\Models\RuangAjaran;
use App\Models\Siswa;
use App\Models\StudentEnrollment;
use App\Services\AttendanceScheduleMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DataApiController extends Controller
{
    private const MASTER_LIMIT = 500;

    private const LOG_PER_PAGE = 50;

    private const MAX_PER_PAGE = 500;

    public function __construct(
        private AttendanceScheduleMatcher $scheduleMatcher
    ) {}

    public function lokasi(): JsonResponse
    {
        $rows = Lokasi::query()
            ->with('labkom')
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function labkom(): JsonResponse
    {
        $rows = Labkom::query()
            ->with(['lokasi', 'ruangAjaran'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function pengguna(): JsonResponse
    {
        $rows = Pengguna::query()
            ->with(['guru', 'siswa.kelas'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function kelas(): JsonResponse
    {
        $rows = Kelas::query()
            ->with(['siswa.pengguna', 'jadwalAjaran', 'jadwalPinjaman'])
            ->orderBy('nama_kelas')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function guru(): JsonResponse
    {
        $rows = Guru::query()
            ->with(['pengguna', 'mapel', 'jadwalAjaran'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function siswa(Request $request): JsonResponse
    {
        $perPage = $request->query('per_page', self::MASTER_LIMIT);
        $perPage = is_numeric($perPage) ? (int) $perPage : self::MASTER_LIMIT;
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));

        $page = $request->query('page', 1);
        $page = is_numeric($page) ? (int) $page : 1;
        $page = max(1, $page);

        $query = Siswa::query()
            ->with(['pengguna', 'kelas'])
            ->orderBy('nisn');

        $nisn = $request->query('nisn');
        if (is_string($nisn) && $nisn !== '') {
            $query->where('nisn', $nisn);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function rfidCard(): JsonResponse
    {
        $rows = RfidCard::query()
            ->orderBy('uid')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function logAkses(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', self::LOG_PER_PAGE);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = LogAkses::query()
            ->with(['rfidCard', 'lokasi'])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->items();

        // Sematkan info mata pelajaran & guru secara runtime. Matcher juga
        // melengkapi tipe/kelas dari v_scan_lookup lewat uid.
        $matches = $this->scheduleMatcher->matchBatch($items);

        $data = array_map(function (LogAkses $log, int $index) use ($matches) {
            $match = $matches[$index] ?? null;

            $log->setAttribute('mapel', $match['mapel'] ?? null);
            $log->setAttribute('guru', $match['guru'] ?? null);
            $log->setAttribute('jenis_jadwal', $match['jenis_jadwal'] ?? null);
            $log->setAttribute('jam_pelajaran', $match
                ? $match['jam_mulai'].' - '.$match['jam_selesai']
                : null);

            return $log;
        }, $items, array_keys($items));

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function mapel(): JsonResponse
    {
        $rows = Mapel::query()
            ->with(['guru.pengguna', 'jadwalAjaran', 'jadwalPinjaman'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function ruangAjaran(): JsonResponse
    {
        $rows = RuangAjaran::query()
            ->with(['labkom.lokasi', 'jadwalAjaran', 'jadwalPinjaman'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function jadwalAjaran(): JsonResponse
    {
        $rows = JadwalAjaran::query()
            ->with(['mapel', 'ruangAjaran', 'kelas', 'guru.pengguna'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function jadwalPinjaman(): JsonResponse
    {
        $rows = JadwalPinjaman::query()
            ->with([
                'mapel',
                'peminjam' => fn ($query) => $query->select('id', 'name', 'email'),
                'ruangAjaran',
                'kelas',
            ])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function academicYears(): JsonResponse
    {
        $rows = AcademicYear::query()
            ->with('studentEnrollments')
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function enrollments(): JsonResponse
    {
        $rows = StudentEnrollment::query()
            ->with(['siswa.pengguna', 'kelas', 'academicYear'])
            ->orderBy('id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function vScanLookup(): JsonResponse
    {
        $rows = DB::table('v_scan_lookup')
            ->orderBy('pengguna_id')
            ->limit(self::MASTER_LIMIT)
            ->get();

        return response()->json(['data' => $rows]);
    }
}
