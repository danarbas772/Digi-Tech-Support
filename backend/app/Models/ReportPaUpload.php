<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportPaUpload extends Model
{
    use HasFactory;

    protected $fillable = [
        'slot_key',
        'tahun',
        'bulan',
        'original_filename',
        'file_size',
        'status',
        'total_rows',
        'matched_count',
        'unmatched_count',
        'saved_values_count',
        'summary_json',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'tahun' => 'integer',
            'bulan' => 'integer',
            'file_size' => 'integer',
            'total_rows' => 'integer',
            'matched_count' => 'integer',
            'unmatched_count' => 'integer',
            'saved_values_count' => 'integer',
            'summary_json' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
