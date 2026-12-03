<?php

use App\Http\Controllers\Api\AuthTokenController;
use App\Http\Controllers\Api\DataApiController;
use App\Http\Controllers\Api\LogAksesController;
use App\Http\Controllers\Api\MasterStoreController;
use Illuminate\Support\Facades\Route;

// Route API untuk aplikasi scan eksternal.
// Middleware 'api' memastikan response error berupa JSON bukan redirect.
Route::middleware('api')->group(function () {
    Route::get('/log-akses/health', [LogAksesController::class, 'health']);
    Route::post('/auth/token', [AuthTokenController::class, 'store'])->middleware('throttle:5,1');

    // API token required — kirim Bearer token di Authorization header.
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/log-akses/batch', [LogAksesController::class, 'storeBatch']);
        Route::post('/kelas', [MasterStoreController::class, 'kelas']);
        Route::post('/siswa', [MasterStoreController::class, 'siswa']);
        Route::post('/guru', [MasterStoreController::class, 'guru']);
        Route::post('/student-enrollments', [MasterStoreController::class, 'enrollments']);
        Route::post('/rfid-card', [MasterStoreController::class, 'rfidCard']);
    });
});

Route::middleware(['api', 'auth:sanctum'])->prefix('data')->group(function () {
    Route::get('/lokasi', [DataApiController::class, 'lokasi']);
    Route::get('/labkom', [DataApiController::class, 'labkom']);
    Route::get('/pengguna', [DataApiController::class, 'pengguna']);
    Route::get('/kelas', [DataApiController::class, 'kelas']);
    Route::get('/guru', [DataApiController::class, 'guru']);
    Route::get('/siswa', [DataApiController::class, 'siswa']);
    Route::get('/rfid-card', [DataApiController::class, 'rfidCard']);
    Route::get('/log-akses', [DataApiController::class, 'logAkses']);
    Route::get('/mapel', [DataApiController::class, 'mapel']);
    Route::get('/ruang-ajaran', [DataApiController::class, 'ruangAjaran']);
    Route::get('/jadwal-ajaran', [DataApiController::class, 'jadwalAjaran']);
    Route::get('/jadwal-pinjaman', [DataApiController::class, 'jadwalPinjaman']);
    Route::get('/academic-years', [DataApiController::class, 'academicYears']);
    Route::get('/student-enrollments', [DataApiController::class, 'enrollments']);
    Route::get('/v-scan-lookup', [DataApiController::class, 'vScanLookup']);
});
