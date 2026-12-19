<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CutiFinalSchedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'tahun',
        'bulan',
        'layanan',
        'original_filename',
        'file_path',
        'mime_type',
        'file_size',
        'notes',
        'source_sheet',
        'imported_nakers_count',
        'imported_entries_count',
        'imported_layanans',
        'shift_summary',
        'change_summary',
        'approved_requests_count',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'tahun'                   => 'integer',
            'bulan'                   => 'integer',
            'file_size'               => 'integer',
            'imported_nakers_count'   => 'integer',
            'imported_entries_count'  => 'integer',
            'imported_layanans'       => 'array',
            'shift_summary'           => 'array',
            'change_summary'          => 'array',
            'approved_requests_count' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CutiFinalScheduleEntry::class, 'final_schedule_id');
    }
}
