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
        'site',
        'gender',
        'level',
        'total_hari_kerja',
        'sk_days',
        'iz_days',
        'ik_days',
        'al_days',
        'cuti_days',
        'ctsk_days',
        'ctd_days',
        'rsgn_days',
        'tr_days',
        'total_tidak_masuk_tanpa_cuti',
        'total_masuk_tanpa_cuti',
        'total_tidak_masuk_dengan_cuti',
        'total_masuk_dengan_cuti',
        'jumlah_telat',
        'total_ketepatan_hadir',
        'kehadiran_pct',
        'kehadiran_dengan_cuti_pct',
        'ketepatan_hadir_pct',
        'total_late_minutes',
        'catatan',
        'ket_telat',
        'ket_sakit_ctd',
        'daily_shifts',
    ];

    protected function casts(): array
    {
        return [
            'tahun'                          => 'integer',
            'bulan'                          => 'integer',
            'total_hari_kerja'               => 'integer',
            'sk_days'                        => 'integer',
            'iz_days'                        => 'integer',
            'ik_days'                        => 'integer',
            'al_days'                        => 'integer',
            'cuti_days'                      => 'integer',
            'ctsk_days'                      => 'integer',
            'ctd_days'                       => 'integer',
            'rsgn_days'                      => 'integer',
            'tr_days'                        => 'integer',
            'total_tidak_masuk_tanpa_cuti'   => 'integer',
            'total_masuk_tanpa_cuti'         => 'integer',
            'total_tidak_masuk_dengan_cuti'  => 'integer',
            'total_masuk_dengan_cuti'        => 'integer',
            'jumlah_telat'                   => 'integer',
            'total_ketepatan_hadir'          => 'integer',
            'kehadiran_pct'                  => 'float',
            'kehadiran_dengan_cuti_pct'      => 'float',
            'ketepatan_hadir_pct'            => 'float',
            'total_late_minutes'             => 'integer',
            'daily_shifts'                   => 'array',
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
