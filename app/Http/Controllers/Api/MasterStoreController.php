<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreKelasBatch;
use App\Models\Kelas;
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
}
