<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PresensiDiklat extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'diklat_id' => 'integer',
        'user_id' => 'integer',
        'hadir' => 'boolean',
        'diubah_oleh' => 'integer',
    ];
}
