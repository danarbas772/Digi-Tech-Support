<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CutiLabul extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'tahun',
        'bulan',
        'layanan',
        'source_type',
        'original_filename',
        'file_path',
        'mime_type',
        'file_size',
        'notes',
        'source_sheet',
        'imported_nakers_count',
        'below_hundred_count',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'tahun'                 => 'integer',
            'bulan'                 => 'integer',
            'file_size'             => 'integer',
            'imported_nakers_count' => 'integer',
            'below_hundred_count'   => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CutiLabulEntry::class, 'labul_id');
    }
}
