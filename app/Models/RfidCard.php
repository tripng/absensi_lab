<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RfidCard extends Model
{
    protected $table = 'rfid_card';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'uid';

    protected $keyType = 'string';

    protected $fillable = [
        'uid', 'nisn', 'status', 'tanggal_terdaftar',
    ];
}
