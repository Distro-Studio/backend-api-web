<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Pengumuman extends Model
{
    use HasFactory;
    protected $guarded = ['id'];
    protected $table = 'pengumumans';

    protected $casts = [
        'id' => 'integer',
        'user_id' => 'array',
        'is_read' => 'integer',
        'push_dikirim_pada' => 'datetime',
    ];

    /** Belum pernah dikirim, dan hari ini berada dalam masa tayang. */
    public function scopeSiapDikirim($query)
    {
        $hariIni = now('Asia/Jakarta')->format('Y-m-d');

        return $query->whereNull('push_dikirim_pada')->where('tgl_mulai', '<=', $hariIni)->where('tgl_berakhir', '>=', $hariIni);
    }

    public function pembaca()
    {
        return $this->belongsToMany(User::class, 'pengumuman_dibacas', 'pengumuman_id', 'user_id')->withTimestamps();
    }

    /**
     * Get the users that owns the Pengumuman
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function users(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
