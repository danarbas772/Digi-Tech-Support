<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentShortcut extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'url',
        'icon_url',
        'category',
        'description',
    ];

    /**
     * Pemilik shortcut link.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
