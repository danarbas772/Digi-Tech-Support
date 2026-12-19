<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CutiFinalScheduleEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'final_schedule_id',
        'user_id',
        'tahun',
        'bulan',
        'row_order',
        'nama',
        'norm_nama',
        'email_corpo',
        'nip',
        'username_sip',
        'finger_id',
        'gender',
        'level',
        'layanan',
        'norm_layanan',
        'team_leader',
        'days',
        'shift_summary',
        'total_hari_kerja',
        'total_hari',
        'kesesuaian',
        'is_resigned',
        'prev_layanan',
        'change_status',
        'change_notes',
    ];

    protected function casts(): array
    {
        return [
            'tahun'            => 'integer',
            'bulan'            => 'integer',
            'row_order'        => 'integer',
            'days'             => 'array',
            'shift_summary'    => 'array',
            'total_hari_kerja' => 'integer',
            'total_hari'       => 'integer',
            'is_resigned'      => 'boolean',
        ];
    }

    public function finalSchedule(): BelongsTo
    {
        return $this->belongsTo(CutiFinalSchedule::class, 'final_schedule_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
