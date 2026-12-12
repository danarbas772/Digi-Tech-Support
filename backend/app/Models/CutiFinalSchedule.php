<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'approved_requests_count',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'tahun'                   => 'integer',
            'bulan'                   => 'integer',
            'file_size'               => 'integer',
            'approved_requests_count' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
