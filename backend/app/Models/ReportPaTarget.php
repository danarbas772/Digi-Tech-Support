<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReportPaTarget extends Model
{
    use HasFactory;

    protected $fillable = [
        'template_key',
        'tahun',
        'bulan',
        'indicator_code',
        'target_value',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'tahun' => 'integer',
            'bulan' => 'integer',
            'target_value' => 'float',
        ];
    }
}

