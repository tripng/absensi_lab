<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * siswa — many-to-one kelas, 1:1 ke pengguna via pengguna_id.
 * PK string `nisn` (bukan int shared-PK lagi) → $incrementing=false, $keyType='string'.
 */
class Siswa extends Model
{
    protected $table = 'siswa';

    protected $primaryKey = 'nisn';

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'nisn', 'pengguna_id', 'tahun_masuk', 'kelas_id',
    ];

    public function pengguna(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'id');
    }

    public function kelas(): BelongsTo
    {
        // siswa.kelas_id (int) → kelas.id (int)
        return $this->belongsTo(Kelas::class, 'kelas_id', 'id');
    }
}
