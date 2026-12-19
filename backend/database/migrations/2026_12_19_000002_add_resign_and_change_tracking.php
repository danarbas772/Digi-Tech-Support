<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('resigned_year')->nullable()->after('ploting_history');
            $table->unsignedTinyInteger('resigned_month')->nullable()->after('resigned_year');
            $table->timestamp('resigned_at')->nullable()->after('resigned_month');
            $table->string('resign_reason')->nullable()->after('resigned_at');
        });

        Schema::table('cuti_kuotas', function (Blueprint $table) {
            $table->boolean('is_resigned')->default(false)->after('monthly_usage');
            $table->unsignedSmallInteger('resigned_year')->nullable()->after('is_resigned');
            $table->unsignedTinyInteger('resigned_month')->nullable()->after('resigned_year');
        });

        Schema::table('cuti_final_schedule_entries', function (Blueprint $table) {
            $table->boolean('is_resigned')->default(false)->after('kesesuaian');
            $table->string('prev_layanan')->nullable()->after('is_resigned');
            $table->string('change_status', 50)->nullable()->after('prev_layanan');
            $table->string('change_notes', 500)->nullable()->after('change_status');
        });

        Schema::table('cuti_final_schedules', function (Blueprint $table) {
            $table->json('change_summary')->nullable()->after('shift_summary');
        });

        // Backfill naker bertanda RESIGN yang sudah tersimpan di cuti_final_schedule_entries sebelumnya
        $this->backfillExistingResignEntries();
    }

    private function backfillExistingResignEntries(): void
    {
        $entries = DB::table('cuti_final_schedule_entries')
            ->orderBy('tahun')
            ->orderBy('bulan')
            ->get();

        foreach ($entries as $entry) {
            $days = json_decode((string)$entry->days, true);
            if (!is_array($days)) {
                continue;
            }

            $hasResign = false;
            foreach ($days as $code) {
                if (strtoupper(trim((string)$code)) === 'RESIGN') {
                    $hasResign = true;
                    break;
                }
            }

            if (!$hasResign) {
                continue;
            }

            $resYear = (int)$entry->tahun;
            $resMonth = (int)$entry->bulan;
            $nextYear = $resMonth === 12 ? $resYear + 1 : $resYear;
            $nextMonth = $resMonth === 12 ? 1 : $resMonth + 1;
            $months = [
                1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
            ];
            $curLabel = ($months[$resMonth] ?? $resMonth) . ' ' . $resYear;
            $nextLabel = ($months[$nextMonth] ?? $nextMonth) . ' ' . $nextYear;

            DB::table('cuti_final_schedule_entries')
                ->where('id', $entry->id)
                ->update([
                    'is_resigned'   => true,
                    'change_status' => 'resign',
                    'change_notes'  => "Tertanda RESIGN di jadwal {$curLabel}; tereliminasi otomatis mulai {$nextLabel}.",
                ]);

            $matchedUser = null;
            if ($entry->user_id) {
                $matchedUser = DB::table('users')->where('id', $entry->user_id)->first();
            }
            if (!$matchedUser && !empty($entry->norm_nama)) {
                $matchedUser = DB::table('users')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$entry->norm_nama])
                    ->first();
            }

            if ($matchedUser) {
                $existingHistory = json_decode((string)$matchedUser->ploting_history, true);
                if (!is_array($existingHistory)) {
                    $existingHistory = [];
                }
                $alreadyRecorded = false;
                foreach ($existingHistory as $h) {
                    if (($h['event_type'] ?? '') === 'resign'
                        && (int)($h['resigned_year'] ?? 0) === $resYear
                        && (int)($h['resigned_month'] ?? 0) === $resMonth) {
                        $alreadyRecorded = true;
                        break;
                    }
                }
                if (!$alreadyRecorded) {
                    $existingHistory[] = [
                        'event_type'     => 'resign',
                        'source'         => 'jadwal_final',
                        'from_jabatan'   => $matchedUser->jabatan ?: $entry->layanan,
                        'to_jabatan'     => 'RESIGN',
                        'from_role'      => null,
                        'to_role'        => 'RESIGN',
                        'resigned_year'  => $resYear,
                        'resigned_month' => $resMonth,
                        'period_label'   => $curLabel,
                        'effective_from' => $nextLabel,
                        'schedule_id'    => $entry->final_schedule_id,
                        'notes'          => "Tertanda RESIGN pada Jadwal Final {$curLabel} (tereliminasi mulai {$nextLabel})",
                        'changed_at'     => now()->toIso8601String(),
                    ];
                }

                DB::table('users')->where('id', $matchedUser->id)->update([
                    'resigned_year'   => $resYear,
                    'resigned_month'  => $resMonth,
                    'resigned_at'     => now(),
                    'resign_reason'   => "RESIGN pada Jadwal Final {$curLabel}",
                    'ploting_history' => json_encode($existingHistory, JSON_UNESCAPED_UNICODE),
                ]);
            }

            DB::table('cuti_kuotas')
                ->where(function ($q) use ($entry, $matchedUser) {
                    if ($matchedUser) {
                        $q->where('user_id', $matchedUser->id)
                          ->orWhereRaw('LOWER(TRIM(nama)) = ?', [$entry->norm_nama]);
                    } else {
                        $q->whereRaw('LOWER(TRIM(nama)) = ?', [$entry->norm_nama]);
                    }
                })
                ->update([
                    'is_resigned'    => true,
                    'resigned_year'  => $resYear,
                    'resigned_month' => $resMonth,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('cuti_final_schedules', function (Blueprint $table) {
            $table->dropColumn('change_summary');
        });

        Schema::table('cuti_final_schedule_entries', function (Blueprint $table) {
            $table->dropColumn(['is_resigned', 'prev_layanan', 'change_status', 'change_notes']);
        });

        Schema::table('cuti_kuotas', function (Blueprint $table) {
            $table->dropColumn(['is_resigned', 'resigned_year', 'resigned_month']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['resigned_year', 'resigned_month', 'resigned_at', 'resign_reason']);
        });
    }
};
