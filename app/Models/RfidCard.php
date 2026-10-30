<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RfidCard extends Model
{
    protected $table = 'rfid_card';

    public $timestamps = false;

    protected $fillable = [
        'uid', 'pengguna_id', 'status', 'tanggal_terdaftar',
    ];

    public function pengguna(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'id');
    }
}
