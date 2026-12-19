<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected string $guard_name = 'sanctum';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'gender',
        'jabatan',
        'join_date',
        'finger_id',
        'team_leader',
        'signature',
        'ploting_history',
        'resigned_year',
        'resigned_month',
        'resigned_at',
        'resign_reason',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $appends = [
        'signature_url',
        'resign_effective_label',
    ];

    public function getResignEffectiveLabelAttribute(): ?string
    {
        return $this->resignEffectiveLabel();
    }

    public function getSignatureUrlAttribute(): ?string
    {
        if ($this->signature) {
            return asset('storage/' . $this->signature);
        }
        return null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'join_date' => 'date:Y-m-d',
            'password' => 'hashed',
            'ploting_history' => 'array',
            'resigned_year' => 'integer',
            'resigned_month' => 'integer',
            'resigned_at' => 'datetime',
        ];
    }

    /**
     * Cek apakah user sudah tereliminasi (resign) untuk periode (tahun, bulan) target.
     */
    public function isResignedForPeriod(int $year, int $month): bool
    {
        if (!$this->resigned_year || !$this->resigned_month) {
            return false;
        }
        return ($year * 12 + $month) > ($this->resigned_year * 12 + $this->resigned_month);
    }

    /**
     * Label bulan mulai tereliminasi (bulan setelah resigned_year/resigned_month).
     */
    public function resignEffectiveLabel(): ?string
    {
        if (!$this->resigned_year || !$this->resigned_month) {
            return null;
        }
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $nextYear = $this->resigned_month === 12 ? $this->resigned_year + 1 : $this->resigned_year;
        $nextMonth = $this->resigned_month === 12 ? 1 : $this->resigned_month + 1;
        return ($months[$nextMonth] ?? $nextMonth) . ' ' . $nextYear;
    }
}
