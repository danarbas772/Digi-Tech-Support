<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UserImportBatch extends Model
{
    protected $fillable = [
        'tahun',
        'bulan',
        'period_label',
        'title',
        'original_filename',
        'file_path',
        'mime_type',
        'file_size',
        'status',
        'total_count',
        'inserted_count',
        'updated_count',
        'mutated_count',
        'resigned_count',
        'notes',
        'uploaded_by',
        'uploader_name',
        'rolled_back_by',
        'rolled_back_by_name',
        'rolled_back_at',
        'rollback_reason',
        'rollback_summary',
    ];

    protected function casts(): array
    {
        return [
            'tahun'            => 'integer',
            'bulan'            => 'integer',
            'file_size'        => 'integer',
            'total_count'      => 'integer',
            'inserted_count'   => 'integer',
            'updated_count'    => 'integer',
            'mutated_count'    => 'integer',
            'resigned_count'   => 'integer',
            'rolled_back_at'   => 'datetime',
            'rollback_summary' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function rolledBackByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rolled_back_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(UserImportItem::class, 'batch_id');
    }
}
