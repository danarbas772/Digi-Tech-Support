<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserImportItem extends Model
{
    protected $fillable = [
        'batch_id',
        'user_id',
        'action_type',
        'user_name',
        'user_email',
        'before_snapshot',
        'after_snapshot',
        'changes',
        'rollback_status',
        'rollback_note',
    ];

    protected function casts(): array
    {
        return [
            'before_snapshot' => 'array',
            'after_snapshot'  => 'array',
            'changes'         => 'array',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(UserImportBatch::class, 'batch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
