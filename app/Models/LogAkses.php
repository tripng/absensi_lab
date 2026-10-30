<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LogAkses extends Model
{
    protected $table = 'log_akses';

    public $timestamps = false;

    protected $guarded = [];

    public function rfidCard(): BelongsTo
    {
        return $this->belongsTo(RfidCard::class, 'rfid_id', 'id');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(Lokasi::class, 'lokasi_id', 'id');
    }
}
