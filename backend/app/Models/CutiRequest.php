<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CutiRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'nama',
        'layanan',
        'request_type',
        'start_date',
        'end_date',
        'dates_requested',
        'dates_approved',
        'total_days',
        'alasan',
        'evidence_path',
        'evidence_original_name',
        'evidence_mime_type',
        'evidence_size',
        'evidence_original_size',
        'evidence_compression_engine',
        'kehadiran_pct',
        'ketepatan_hadir_pct',
        'late_minutes',
        'status',
        'switch_notes',
        'approved_by',
        'approved_at',
        'company_approved',
        'company_approved_at',
        'company_approved_by',
        'company_notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date'          => 'date',
            'end_date'            => 'date',
            'dates_requested'     => 'array',
            'dates_approved'      => 'array',
            'total_days'          => 'integer',
            'kehadiran_pct'       => 'float',
            'ketepatan_hadir_pct' => 'float',
            'late_minutes'        => 'integer',
            'approved_at'            => 'datetime',
            'company_approved'       => 'boolean',
            'company_approved_at'    => 'datetime',
            'evidence_size'          => 'integer',
            'evidence_original_size' => 'integer',
        ];
    }

    protected $appends = [
        'has_evidence',
        'evidence_kind',
        'evidence_savings_pct',
    ];

    public function getHasEvidenceAttribute(): bool
    {
        return !empty($this->evidence_path);
    }

    public function getEvidenceKindAttribute(): ?string
    {
        if (empty($this->evidence_path)) {
            return null;
        }
        $mime = strtolower((string)$this->evidence_mime_type);
        $name = strtolower((string)($this->evidence_original_name ?: $this->evidence_path));
        if ($mime === 'application/pdf' || str_ends_with($name, '.pdf')) {
            return 'pdf';
        }
        return 'image';
    }

    public function getEvidenceSavingsPctAttribute(): float
    {
        $orig = (int)($this->evidence_original_size ?? 0);
        $comp = (int)($this->evidence_size ?? 0);
        if ($orig <= 0 || $comp <= 0 || $comp >= $orig) {
            return 0.0;
        }
        return round((($orig - $comp) / $orig) * 100, 1);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function companyApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_approved_by');
    }
}
