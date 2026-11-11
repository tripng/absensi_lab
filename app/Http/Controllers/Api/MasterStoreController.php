<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEnrollmentBatch;
use App\Http\Requests\StoreGuruBatch;
use App\Http\Requests\StoreKelasBatch;
use App\Http\Requests\StoreRfidCardBatch;
use App\Http\Requests\StoreSiswaBatch;
use App\Models\Guru;
use App\Models\Kelas;
use App\Models\Pengguna;
use App\Models\RfidCard;
use App\Models\Siswa;
use App\Models\StudentEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class MasterStoreController extends Controller
{
    /**
     * Store a batch of kelas records.
     *
     * Deduplication is application-level because the `kelas` table has no
     * unique index on `nama_kelas`. Existing rows and repeated names inside
     * the same payload are counted as duplicates and left untouched.
     */
    public function kelas(StoreKelasBatch $request): JsonResponse
    {
        $data = $request->validated()['data'];
        $total = count($data);

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Empty batch — no records to insert.',
                'inserted' => 0,
                'duplicates' => 0,
                'total_received' => 0,
            ], 422);
        }

        $inserted = 0;
        $duplicates = 0;

        DB::transaction(function () use ($data, &$inserted, &$duplicates) {
            foreach (array_chunk($data, 500) as $chunk) {
                foreach ($chunk as $item) {
                    $kelas = Kelas::firstOrCreate(
                        ['nama_kelas' => $item['nama_kelas']],
                        [
                            'tingkat' => $item['tingkat'] ?? null,
                            'tahun_ajaran' => $item['tahun_ajaran'] ?? null,
                        ]
                    );

                    if ($kelas->wasRecentlyCreated) {
                        $inserted++;
                    } else {
                        $duplicates++;
                    }
                }
            }
        });

        if ($inserted === $total) {
            $message = 'All records inserted successfully.';
        } elseif ($inserted > 0) {
            $message = "$inserted of $total records inserted; $duplicates duplicates skipped.";
        } else {
            $message = 'All records were duplicates; nothing inserted.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'total_received' => $total,
        ]);
    }

    /**
     * Store a batch of siswa records.
     *
     * Each new student gets a `pengguna` row (tipe=siswa) and a `siswa` row
     * linked through `pengguna_id`. Deduplication is by `nisn`: existing NISN
     * or repeated NISN inside the payload is counted as a duplicate. The
     * optional `kelas` is a `nama_kelas` string; if no match is found the
     * student is stored with a null `kelas_id`.
     */
    public function siswa(StoreSiswaBatch $request): JsonResponse
    {
        $data = $request->validated()['data'];
        $total = count($data);

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Empty batch — no records to insert.',
                'inserted' => 0,
                'duplicates' => 0,
                'total_received' => 0,
            ], 422);
        }

        $kelasNames = collect($data)
            ->pluck('kelas')
            ->filter(fn ($nama) => $nama !== null && $nama !== '')
            ->unique()
            ->values()
            ->all();

        $kelasIds = Kelas::query()
            ->whereIn('nama_kelas', $kelasNames)
            ->pluck('id', 'nama_kelas')
            ->all();

        $existingNisn = Siswa::query()
            ->whereIn('nisn', collect($data)->pluck('nisn')->unique()->all())
            ->pluck('nisn')
            ->flip()
            ->all();

        $seenNisn = [];
        $inserted = 0;
        $duplicates = 0;

        DB::transaction(function () use ($data, $kelasIds, &$existingNisn, &$seenNisn, &$inserted, &$duplicates) {
            foreach (array_chunk($data, 500) as $chunk) {
                foreach ($chunk as $item) {
                    $nisn = $item['nisn'];

                    if (isset($existingNisn[$nisn]) || isset($seenNisn[$nisn])) {
                        $duplicates++;

                        continue;
                    }

                    $seenNisn[$nisn] = true;

                    $penggunaData = [
                        'tipe' => 'siswa',
                        'nama' => $item['nama'],
                        'foto_path' => $item['foto_path'] ?? null,
                    ];

                    if (isset($item['status_aktif'])) {
                        $penggunaData['status_aktif'] = $item['status_aktif'];
                    }

                    $pengguna = Pengguna::create($penggunaData);

                    Siswa::create([
                        'pengguna_id' => $pengguna->id,
                        'nisn' => $nisn,
                        'tahun_masuk' => $item['tahun_masuk'],
                        'kelas_id' => isset($item['kelas']) ? ($kelasIds[$item['kelas']] ?? null) : null,
                    ]);

                    $inserted++;
                }
            }
        });

        if ($inserted === $total) {
            $message = 'All records inserted successfully.';
        } elseif ($inserted > 0) {
            $message = "$inserted of $total records inserted; $duplicates duplicates skipped.";
        } else {
            $message = 'All records were duplicates; nothing inserted.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'total_received' => $total,
        ]);
    }

    /**
     * Store a batch of guru records.
     *
     * Each new teacher gets a `pengguna` row (tipe=guru) and a `guru` row
     * sharing its primary key (`guru.id = pengguna.id`, not auto-increment).
     * Deduplication is by `nip`: existing NIP or a repeated NIP inside the
     * payload is counted as a duplicate and left untouched.
     */
    public function guru(StoreGuruBatch $request): JsonResponse
    {
        $data = $request->validated()['data'];
        $total = count($data);

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Empty batch — no records to insert.',
                'inserted' => 0,
                'duplicates' => 0,
                'total_received' => 0,
            ], 422);
        }

        $existingNips = Guru::query()
            ->whereIn('nip', collect($data)->pluck('nip')->unique()->all())
            ->pluck('nip')
            ->flip()
            ->all();

        $seenNips = [];
        $inserted = 0;
        $duplicates = 0;

        DB::transaction(function () use ($data, &$existingNips, &$seenNips, &$inserted, &$duplicates) {
            foreach (array_chunk($data, 500) as $chunk) {
                foreach ($chunk as $item) {
                    $nip = $item['nip'];

                    if (isset($existingNips[$nip]) || isset($seenNips[$nip])) {
                        $duplicates++;

                        continue;
                    }

                    $seenNips[$nip] = true;

                    $penggunaData = [
                        'tipe' => 'guru',
                        'nama' => $item['nama'],
                        'foto_path' => $item['foto_path'] ?? null,
                    ];

                    if (isset($item['status_aktif'])) {
                        $penggunaData['status_aktif'] = $item['status_aktif'];
                    }

                    $pengguna = Pengguna::create($penggunaData);

                    Guru::create([
                        'id' => $pengguna->id,
                        'nip' => $nip,
                        'jabatan' => $item['jabatan'] ?? null,
                    ]);

                    $inserted++;
                }
            }
        });

        if ($inserted === $total) {
            $message = 'All records inserted successfully.';
        } elseif ($inserted > 0) {
            $message = "$inserted of $total records inserted; $duplicates duplicates skipped.";
        } else {
            $message = 'All records were duplicates; nothing inserted.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'total_received' => $total,
        ]);
    }

    /**
     * Store a batch of RFID cards.
     *
     * `uid` is the primary key and the deduplication key: a card that already
     * exists in the database or repeats inside the payload is counted as a
     * duplicate and left untouched. `nisn` is optional and, when present,
     * must match an existing `siswa.nisn` or `guru.nip` (validated at the
     * request layer). `status` defaults to `aktif`.
     */
    public function rfidCard(StoreRfidCardBatch $request): JsonResponse
    {
        $data = $request->validated()['data'];
        $total = count($data);

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Empty batch — no records to insert.',
                'inserted' => 0,
                'duplicates' => 0,
                'total_received' => 0,
            ], 422);
        }

        $existingUids = RfidCard::query()
            ->whereIn('uid', collect($data)->pluck('uid')->unique()->all())
            ->pluck('uid')
            ->flip()
            ->all();

        $seenUids = [];
        $inserted = 0;
        $duplicates = 0;

        DB::transaction(function () use ($data, &$existingUids, &$seenUids, &$inserted, &$duplicates) {
            foreach (array_chunk($data, 500) as $chunk) {
                foreach ($chunk as $item) {
                    $uid = $item['uid'];

                    if (isset($existingUids[$uid]) || isset($seenUids[$uid])) {
                        $duplicates++;

                        continue;
                    }

                    $seenUids[$uid] = true;

                    RfidCard::create([
                        'uid' => $uid,
                        'nisn' => $item['nisn'] ?? null,
                        'status' => $item['status'] ?? 'aktif',
                        'tanggal_terdaftar' => $item['tanggal_terdaftar'] ?? null,
                    ]);

                    $inserted++;
                }
            }
        });

        if ($inserted === $total) {
            $message = 'All records inserted successfully.';
        } elseif ($inserted > 0) {
            $message = "$inserted of $total records inserted; $duplicates duplicates skipped.";
        } else {
            $message = 'All records were duplicates; nothing inserted.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'total_received' => $total,
        ]);
    }

    /**
     * Store a batch of student_enrollments records.
     *
     * Students are accepted as existing NISN strings; classes and academic
     * years as existing IDs. Deduplication follows the database unique key
     * (student_id, academic_year_id): existing pairs or repeated pairs inside
     * the payload are counted as duplicates and left untouched.
     */
    public function enrollments(StoreEnrollmentBatch $request): JsonResponse
    {
        $data = $request->validated()['data'];
        $total = count($data);

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Empty batch — no records to insert.',
                'inserted' => 0,
                'duplicates' => 0,
                'total_received' => 0,
            ], 422);
        }

        $existingPairs = StudentEnrollment::query()
            ->whereIn('student_id', collect($data)->pluck('student_id')->unique()->all())
            ->whereIn('academic_year_id', collect($data)->pluck('academic_year_id')->unique()->all())
            ->get(['student_id', 'academic_year_id'])
            ->map(fn (StudentEnrollment $enrollment) => $enrollment->student_id.'|'.$enrollment->academic_year_id)
            ->flip()
            ->all();

        $seenPairs = [];
        $inserted = 0;
        $duplicates = 0;

        DB::transaction(function () use ($data, &$existingPairs, &$seenPairs, &$inserted, &$duplicates) {
            foreach (array_chunk($data, 500) as $chunk) {
                foreach ($chunk as $item) {
                    $key = $item['student_id'].'|'.$item['academic_year_id'];

                    if (isset($existingPairs[$key]) || isset($seenPairs[$key])) {
                        $duplicates++;

                        continue;
                    }

                    $seenPairs[$key] = true;

                    StudentEnrollment::create([
                        'student_id' => $item['student_id'],
                        'class_id' => $item['class_id'],
                        'academic_year_id' => $item['academic_year_id'],
                        'status' => $item['status'] ?? 'active',
                    ]);

                    $inserted++;
                }
            }
        });

        if ($inserted === $total) {
            $message = 'All records inserted successfully.';
        } elseif ($inserted > 0) {
            $message = "$inserted of $total records inserted; $duplicates duplicates skipped.";
        } else {
            $message = 'All records were duplicates; nothing inserted.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'total_received' => $total,
        ]);
    }
}
