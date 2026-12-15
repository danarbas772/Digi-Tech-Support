<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CutiLabulEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'labul_id',
        'user_id',
        'kuota_id',
        'tahun',
        'bulan',
        'nama',
        'norm_nama',
        'username_sip',
        'layanan',
        'kehadiran_pct',
        'ketepatan_hadir_pct',
        'total_late_minutes',
        'catatan',
    ];

    protected function casts(): array
    {
        return [
            'tahun'               => 'integer',
            'bulan'               => 'integer',
            'kehadiran_pct'       => 'float',
            'ketepatan_hadir_pct' => 'float',
            'total_late_minutes'  => 'integer',
        ];
    }

    public function labul(): BelongsTo
    {
        return $this->belongsTo(CutiLabul::class, 'labul_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function kuota(): BelongsTo
    {
        return $this->belongsTo(CutiKuota::class, 'kuota_id');
    }
}
