<?php

namespace App\Services;

use App\Models\AgentShortcut;
use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiLabul;
use App\Models\CutiLabulEntry;
use App\Models\CutiRequest;
use App\Models\Gangguan;
use App\Models\OperationalTemplate;
use App\Models\User;
use App\Models\UserImportBatch;
use App\Models\UserImportItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class UserImportService
{
    private const MONTH_MAP = [
        'januari' => 1, 'january' => 1, 'jan' => 1,
        'februari' => 2, 'february' => 2, 'feb' => 2,
        'maret' => 3, 'march' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5, 'may' => 5,
        'juni' => 6, 'june' => 6, 'jun' => 6,
        'juli' => 7, 'july' => 7, 'jul' => 7,
        'agustus' => 8, 'august' => 8, 'agu' => 8, 'aug' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
        'november' => 11, 'nov' => 11, 'nop' => 11,
        'desember' => 12, 'december' => 12, 'des' => 12, 'dec' => 12,
    ];

    public function __construct(private CutiRuleService $ruleService)
    {
    }

    /**
     * Deteksi periode tahun & bulan dari nama file atau fallback ke bulan WIB berjalan.
     */
    public function detectPeriodFromFilename(string $filename): array
    {
        $nowWib = Carbon::now('Asia/Jakarta');
        $lower = strtolower($filename);

        $detectedMonth = null;
        foreach (self::MONTH_MAP as $token => $num) {
            if (preg_match('/(?:^|[^a-z])' . preg_quote($token, '/') . '(?:$|[^a-z])/i', $lower)) {
                $detectedMonth = $num;
                break;
            }
        }

        $detectedYear = null;
        if (preg_match('/(?:^|[^0-9])(20[2-4][0-9])(?:$|[^0-9])/', $lower, $m)) {
            $detectedYear = (int)$m[1];
        }

        $bulan = $detectedMonth ?? (int)$nowWib->month;
        $tahun = $detectedYear ?? (int)$nowWib->year;

        return [
            'tahun'        => $tahun,
            'bulan'        => $bulan,
            'period_label' => $this->ruleService->formatMonthYearLabel($tahun, $bulan),
            'detected'     => $detectedMonth !== null || $detectedYear !== null,
        ];
    }

    /**
     * Ambil snapshot kondisi user & kuotanya sebelum diubah oleh import batch.
     */
    public function captureUserSnapshot(User $user): array
    {
        $user->loadMissing('roles');
        $kuotas = CutiKuota::where('user_id', $user->id)
            ->get()
            ->map(fn (CutiKuota $k) => [
                'id'             => $k->id,
                'tahun'          => (int)$k->tahun,
                'layanan'        => $k->layanan,
                'gender'         => $k->gender,
                'join_date'      => $k->join_date ? Carbon::parse($k->join_date)->format('Y-m-d') : null,
                'finger_id'      => $k->finger_id,
                'team_leader'    => $k->team_leader,
                'is_resigned'    => (bool)$k->is_resigned,
                'resigned_year'  => $k->resigned_year ? (int)$k->resigned_year : null,
                'resigned_month' => $k->resigned_month ? (int)$k->resigned_month : null,
            ])
            ->values()
            ->all();

        return [
            'name'                  => $user->name,
            'email'                 => $user->email,
            'gender'                => $this->ruleService->normalizeGender($user->gender),
            'jabatan'               => $user->jabatan,
            'role'                  => $user->roles->first()?->name ?? 'Agent',
            'join_date'             => $user->join_date?->format('Y-m-d'),
            'finger_id'             => $user->finger_id,
            'team_leader'           => $user->team_leader,
            'resigned_year'         => $user->resigned_year ? (int)$user->resigned_year : null,
            'resigned_month'        => $user->resigned_month ? (int)$user->resigned_month : null,
            'resigned_at'           => $user->resigned_at?->toIso8601String(),
            'resign_reason'         => $user->resign_reason,
            'ploting_history_count' => is_array($user->ploting_history) ? count($user->ploting_history) : 0,
            'kuotas'                => $kuotas,
        ];
    }

    /**
     * Hitung daftar perubahan per field untuk ditampilkan pada riwayat upload.
     */
    public function buildFieldDiffs(?array $before, array $after, bool $isNew, bool $isResignRow): array
    {
        if ($isNew || $before === null) {
            return [[
                'field' => 'created',
                'label' => 'Naker Baru',
                'from'  => null,
                'to'    => ($after['jabatan'] ?: $after['role']) ?: 'Terdaftar Baru',
            ]];
        }

        $diffs = [];
        $fields = [
            'jabatan'     => 'Layanan',
            'role'        => 'Role',
            'gender'      => 'JK',
            'team_leader' => 'Team Leader',
            'join_date'   => 'TMT',
            'finger_id'   => 'ID Finger',
        ];

        foreach ($fields as $key => $label) {
            $oldVal = trim((string)($before[$key] ?? ''));
            $newVal = trim((string)($after[$key] ?? ''));
            if ($key === 'jabatan' && $oldVal !== '' && $newVal !== '' && $this->ruleService->areSameLayanan($oldVal, $newVal)) {
                continue;
            }
            if (strcasecmp($oldVal, $newVal) !== 0 && !($oldVal === '' && $newVal === '')) {
                $diffs[] = [
                    'field' => $key,
                    'label' => $label,
                    'from'  => $oldVal !== '' ? $oldVal : '-',
                    'to'    => $newVal !== '' ? $newVal : '-',
                ];
            }
        }

        if ($isResignRow) {
            $oldRes = !empty($before['resigned_year']) && !empty($before['resigned_month'])
                ? $this->ruleService->formatMonthYearLabel((int)$before['resigned_year'], (int)$before['resigned_month'])
                : 'Aktif';
            $newRes = !empty($after['resigned_year']) && !empty($after['resigned_month'])
                ? 'Resign (' . $this->ruleService->formatMonthYearLabel((int)$after['resigned_year'], (int)$after['resigned_month']) . ')'
                : 'Resign';

            if ($oldRes !== $newRes) {
                $diffs[] = [
                    'field' => 'resign',
                    'label' => 'Status',
                    'from'  => $oldRes,
                    'to'    => $newRes,
                ];
            }
        }

        return $diffs;
    }

    /**
     * Cek relasi operasional user agar rollback user baru tidak memicu cascade delete data penting.
     */
    public function inspectProtectedRelations(User $user): array
    {
        $gangguanCount = Gangguan::where('created_by', $user->id)
            ->orWhere('assigned_to', $user->id)
            ->orWhere('read_by', $user->id)
            ->orWhere('resolved_by', $user->id)
            ->count();

        $affectedAgentCount = DB::table('gangguan_affected_agents')
            ->where('user_id', $user->id)
            ->count();

        $cutiRequestCount = CutiRequest::where('user_id', $user->id)
            ->orWhere('approved_by', $user->id)
            ->orWhere('company_approved_by', $user->id)
            ->count();

        $templateCount = OperationalTemplate::where('user_id', $user->id)->count();
        $shortcutCount = AgentShortcut::where('user_id', $user->id)->count();
        $scheduleCount = CutiFinalSchedule::where('uploaded_by', $user->id)->count()
            + CutiFinalScheduleEntry::where('user_id', $user->id)->count();
        $labulCount = CutiLabul::where('uploaded_by', $user->id)->count()
            + CutiLabulEntry::where('user_id', $user->id)->count();

        $activeKuotaCount = CutiKuota::where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('cuti_diambil', '>', 0)
                    ->orWhere('total_ctd', '>', 0)
                    ->orWhereNotNull('custom_hak_cuti');
            })
            ->count();

        $total = $gangguanCount + $affectedAgentCount + $cutiRequestCount
            + $templateCount + $shortcutCount + $scheduleCount + $labulCount + $activeKuotaCount;

        return [
            'total'                  => $total,
            'gangguans'              => $gangguanCount + $affectedAgentCount,
            'cuti_requests'          => $cutiRequestCount,
            'operational_templates'  => $templateCount,
            'agent_shortcuts'        => $shortcutCount,
            'schedules_and_labuls'   => $scheduleCount + $labulCount,
            'active_kuotas'          => $activeKuotaCount,
        ];
    }

    /**
     * Simulasikan dampak rollback untuk 1 batch upload atau kumpulan batch dalam 1 periode.
     */
    public function previewRollbackBatches(Collection $batches): array
    {
        $batchIds = $batches->pluck('id')->all();
        $orderedBatches = $batches->sortByDesc('id')->values();

        $summary = [
            'batches_count'            => $orderedBatches->count(),
            'total_items'              => 0,
            'will_restore'             => 0,
            'will_delete_safe'         => 0,
            'will_deactivate_preserve' => 0,
            'will_skip_superseded'     => 0,
            'will_skip_missing'        => 0,
        ];

        $periodImpact = $this->summarizeOperationalPeriodImpact($orderedBatches);
        $previewRows = [];
        $alreadySimulatedUsers = [];

        foreach ($orderedBatches as $batch) {
            $items = UserImportItem::where('batch_id', $batch->id)
                ->orderByDesc('id')
                ->get();

            foreach ($items as $item) {
                $summary['total_items']++;
                $userKey = $item->user_id ? ('u_' . $item->user_id) : ('item_' . $item->id);

                // Jika 1 user muncul di multiple batch pada periode yang sama, cukup laporkan state akhir pada batch paling awal
                $plan = $this->classifyRollbackPlan($item, $batch, $batchIds, $alreadySimulatedUsers[$userKey] ?? false);
                $alreadySimulatedUsers[$userKey] = true;

                switch ($plan['outcome']) {
                    case 'restore':
                        $summary['will_restore']++;
                        break;
                    case 'delete_safe':
                        $summary['will_delete_safe']++;
                        break;
                    case 'deactivate_preserve_relations':
                        $summary['will_deactivate_preserve']++;
                        break;
                    case 'skip_superseded':
                        $summary['will_skip_superseded']++;
                        break;
                    default:
                        $summary['will_skip_missing']++;
                        break;
                }

                $previewRows[] = [
                    'item_id'        => $item->id,
                    'batch_id'       => $batch->id,
                    'period_label'   => $batch->period_label,
                    'user_id'        => $item->user_id,
                    'user_name'      => $item->user_name,
                    'user_email'     => $item->user_email,
                    'action_type'    => $item->action_type,
                    'outcome'        => $plan['outcome'],
                    'outcome_label'  => $plan['label'],
                    'reason'         => $plan['reason'],
                    'before_summary' => $plan['before_summary'],
                    'current_summary'=> $plan['current_summary'],
                    'relations'      => $plan['relations'],
                ];
            }
        }

        return [
            'summary'       => $summary,
            'period_impact' => $periodImpact,
            'items'         => $previewRows,
        ];
    }

    /**
     * Eksekusi penarikan data (rollback) untuk kumpulan batch berurutan dari terbaru -> terlama.
     */
    public function executeRollbackBatches(Collection $batches, ?User $actor, ?string $reason = null): array
    {
        $orderedBatches = $batches->sortByDesc('id')->values();
        $batchIds = $orderedBatches->pluck('id')->all();
        $actorName = $actor?->name ?: 'Admin';

        $totals = [
            'batches_rolled_back'      => 0,
            'restored'                 => 0,
            'deleted_safe'             => 0,
            'deactivated_preserve'     => 0,
            'skipped_superseded'       => 0,
            'skipped_missing'          => 0,
        ];

        $periodImpact = $this->summarizeOperationalPeriodImpact($orderedBatches);

        DB::transaction(function () use ($orderedBatches, $batchIds, $actor, $actorName, $reason, &$totals) {
            foreach ($orderedBatches as $batch) {
                $batchSummary = [
                    'restored'             => 0,
                    'deleted_safe'         => 0,
                    'deactivated_preserve' => 0,
                    'skipped_superseded'   => 0,
                    'skipped_missing'      => 0,
                ];

                $items = UserImportItem::where('batch_id', $batch->id)
                    ->orderByDesc('id')
                    ->get();

                foreach ($items as $item) {
                    $result = $this->rollbackSingleItem($item, $batch, $batchIds, $actorName, $reason);
                    $batchSummary[$result]++;
                    $totals[$result]++;
                }

                $batch->update([
                    'status'              => 'rolled_back',
                    'rolled_back_by'      => $actor?->id,
                    'rolled_back_by_name' => $actorName,
                    'rolled_back_at'      => now(),
                    'rollback_reason'     => $reason ? trim($reason) : "Penarikan data plotingan {$batch->period_label}",
                    'rollback_summary'    => $batchSummary,
                ]);
                $totals['batches_rolled_back']++;
            }
        });

        return [
            'summary'       => $totals,
            'period_impact' => $periodImpact,
        ];
    }

    private function summarizeOperationalPeriodImpact(Collection $batches): array
    {
        $periods = $batches
            ->map(fn (UserImportBatch $b) => ['tahun' => (int)$b->tahun, 'bulan' => (int)$b->bulan, 'label' => $b->period_label])
            ->unique(fn ($p) => $p['tahun'] . '-' . $p['bulan'])
            ->values();

        $cutiRequestCount = 0;
        $finalScheduleCount = 0;
        $labulCount = 0;

        foreach ($periods as $p) {
            $cutiRequestCount += CutiRequest::whereYear('start_date', $p['tahun'])
                ->whereMonth('start_date', $p['bulan'])
                ->count();
            $finalScheduleCount += CutiFinalSchedule::where('tahun', $p['tahun'])
                ->where('bulan', $p['bulan'])
                ->count();
            $labulCount += CutiLabul::where('tahun', $p['tahun'])
                ->where('bulan', $p['bulan'])
                ->count();
        }

        return [
            'periods'              => $periods->pluck('label')->all(),
            'cuti_requests_count'  => $cutiRequestCount,
            'final_schedules_count'=> $finalScheduleCount,
            'labul_count'          => $labulCount,
            'notes'                => 'Tiket gangguan, pengajuan cuti/OFF/CTD, jadwal final, labul, template operasional, link eskalasi, dan kredensial login naker tetap aman tidak terhapus.',
        ];
    }

    private function findNewerActiveItemForUser(UserImportItem $item, array $excludedBatchIds): ?UserImportItem
    {
        if (!$item->user_id) {
            return null;
        }

        return UserImportItem::query()
            ->where('user_id', $item->user_id)
            ->where('id', '>', $item->id)
            ->whereNotIn('batch_id', $excludedBatchIds)
            ->whereHas('batch', fn ($q) => $q->where('status', 'active'))
            ->with('batch:id,period_label,tahun,bulan')
            ->orderByDesc('id')
            ->first();
    }

    private function classifyRollbackPlan(
        UserImportItem $item,
        UserImportBatch $batch,
        array $batchesBeingRolledBack,
        bool $alreadyPlannedInSeries = false
    ): array {
        $user = $item->user_id ? User::with('roles')->find($item->user_id) : null;
        $before = $item->before_snapshot;
        $after = $item->after_snapshot ?? [];

        $beforeSummary = $before
            ? trim(($before['jabatan'] ?: 'Tanpa Layanan') . ' · ' . ($before['role'] ?? 'Agent'))
            : 'Belum terdaftar';
        $currentSummary = $user
            ? trim(($user->jabatan ?: 'Tanpa Layanan') . ' · ' . ($user->roles->first()?->name ?? 'Agent'))
            : 'Akun sudah terhapus';

        if (!$user) {
            return [
                'outcome'         => 'skip_missing',
                'label'           => 'Akun Tidak Ditemukan',
                'reason'          => 'Akun sudah tidak ada di database; dilewati.',
                'before_summary'  => $beforeSummary,
                'current_summary' => $currentSummary,
                'relations'       => null,
            ];
        }

        if (!$alreadyPlannedInSeries) {
            $newerItem = $this->findNewerActiveItemForUser($item, $batchesBeingRolledBack);
            if ($newerItem) {
                $newerPeriod = $newerItem->batch?->period_label ?: 'upload lebih baru';
                return [
                    'outcome'         => 'skip_superseded',
                    'label'           => 'Dilewati (Ada Upload Baru)',
                    'reason'          => "Sudah diperbarui oleh upload aktif {$newerPeriod}; tidak ditimpa agar data terbaru tetap aman.",
                    'before_summary'  => $beforeSummary,
                    'current_summary' => $currentSummary,
                    'relations'       => null,
                ];
            }
        }

        if ($item->action_type === 'inserted' && $before === null) {
            $relations = $this->inspectProtectedRelations($user);
            if ($relations['total'] > 0) {
                return [
                    'outcome'         => 'deactivate_preserve_relations',
                    'label'           => 'Non-Aktifkan (Low-Impact)',
                    'reason'          => 'User baru ini sudah memiliki relasi tiket/cuti/template; layanan dilepas & dinonaktifkan tanpa menghapus data terkait.',
                    'before_summary'  => $beforeSummary,
                    'current_summary' => $currentSummary,
                    'relations'       => $relations,
                ];
            }

            return [
                'outcome'         => 'delete_safe',
                'label'           => 'Hapus Bersih User Baru',
                'reason'          => 'User baru ini belum memiliki transaksi/relasi lain; dihapus bersih agar jumlah naker kembali ke kondisi sebelum upload.',
                'before_summary'  => $beforeSummary,
                'current_summary' => $currentSummary,
                'relations'       => $relations,
            ];
        }

        $prevHint = $this->resolvePreviousActivePeriodHint($batch);
        $targetDesc = $before ? trim(($before['jabatan'] ?: 'Tanpa Layanan') . ' (' . ($before['role'] ?? 'Agent') . ')') : 'kondisi awal';

        return [
            'outcome'         => 'restore',
            'label'           => 'Kembalikan ke Data Sebelumnya',
            'reason'          => "Dikembalikan ke {$targetDesc} ({$prevHint}); kuota terpakai, kredensial & tiket tetap utuh.",
            'before_summary'  => $beforeSummary,
            'current_summary' => $currentSummary,
            'relations'       => null,
        ];
    }

    private function rollbackSingleItem(
        UserImportItem $item,
        UserImportBatch $batch,
        array $batchesBeingRolledBack,
        string $actorName,
        ?string $reason
    ): string {
        $user = $item->user_id ? User::with('roles')->find($item->user_id) : null;
        if (!$user) {
            $item->update([
                'rollback_status' => 'skipped_missing',
                'rollback_note'   => 'Akun user sudah tidak ditemukan di database.',
            ]);
            return 'skipped_missing';
        }

        $newerItem = $this->findNewerActiveItemForUser($item, $batchesBeingRolledBack);
        if ($newerItem) {
            $newerPeriod = $newerItem->batch?->period_label ?: 'upload lebih baru';
            $item->update([
                'rollback_status' => 'skipped_superseded',
                'rollback_note'   => "Dilewati karena sudah ditimpa upload aktif {$newerPeriod}.",
            ]);
            return 'skipped_superseded';
        }

        $before = $item->before_snapshot;
        $reasonSuffix = $reason ? (' — ' . trim($reason)) : '';

        // 1. Rollback user yang BARU dibuat oleh upload batch ini
        if ($item->action_type === 'inserted' && $before === null) {
            $relations = $this->inspectProtectedRelations($user);
            if ($relations['total'] === 0) {
                CutiKuota::where('user_id', $user->id)
                    ->where('cuti_diambil', 0)
                    ->where('total_ctd', 0)
                    ->delete();
                $user->tokens()->delete();
                $user->syncRoles([]);
                $item->update([
                    'user_id'         => null,
                    'rollback_status' => 'deleted_safe',
                    'rollback_note'   => "User baru dihapus bersih saat penarikan {$batch->period_label}{$reasonSuffix}",
                ]);
                $user->delete();
                return 'deleted_safe';
            }

            // Low-impact mitigation: lepas layanan & nonaktifkan mulai bulan sebelum batch tanpa hapus relasi
            [$prevYear, $prevMonth] = $this->previousMonthYear((int)$batch->tahun, (int)$batch->bulan);
            $oldJabatan = $user->jabatan;
            $oldRole = $user->roles->first()?->name;

            $user->jabatan = null;
            $user->resigned_year = $prevYear;
            $user->resigned_month = $prevMonth;
            $user->resigned_at = now();
            $user->resign_reason = "Ditarik dari Plotingan {$batch->period_label} (akun dipertahankan demi keamanan relasi data)";

            $this->ruleService->appendUserPlotingHistory($user, [
                'event_type'   => 'import_rollback',
                'source'       => 'import_rollback',
                'from_jabatan' => $oldJabatan,
                'to_jabatan'   => 'NON-AKTIF (TARIK DATA)',
                'from_role'    => $oldRole,
                'to_role'      => $oldRole,
                'period_label' => $batch->period_label,
                'notes'        => "Ditarik dari Plotingan {$batch->period_label}; akun dinonaktifkan tanpa menghapus tiket/cuti terkait{$reasonSuffix}",
                'changed_by'   => $actorName,
            ], false);

            $user->save();
            $user->tokens()->delete();

            CutiKuota::where('user_id', $user->id)
                ->where('cuti_diambil', 0)
                ->where('total_ctd', 0)
                ->whereNull('custom_hak_cuti')
                ->delete();

            CutiKuota::where('user_id', $user->id)->update([
                'is_resigned'    => true,
                'resigned_year'  => $prevYear,
                'resigned_month' => $prevMonth,
            ]);

            $item->update([
                'rollback_status' => 'deactivated_preserve_relations',
                'rollback_note'   => "Dinonaktifkan (low-impact) karena sudah punya {$relations['total']} relasi operasional.",
            ]);
            return 'deactivated_preserve';
        }

        // 2. Rollback user existing ke before_snapshot (misal kondisi Januari sebelum Februari diupload)
        if (!is_array($before)) {
            $item->update([
                'rollback_status' => 'skipped_missing',
                'rollback_note'   => 'Snapshot sebelumnya tidak tersedia.',
            ]);
            return 'skipped_missing';
        }

        $currentJabatan = $user->jabatan;
        $currentRole = $user->roles->first()?->name ?? 'Agent';

        $user->name = $before['name'] ?? $user->name;
        $user->gender = $before['gender'] ?? null;
        $user->jabatan = $before['jabatan'] ?? null;
        $user->join_date = !empty($before['join_date']) ? $before['join_date'] : null;
        $user->finger_id = $before['finger_id'] ?? null;
        $user->team_leader = $before['team_leader'] ?? null;
        $user->resigned_year = !empty($before['resigned_year']) ? (int)$before['resigned_year'] : null;
        $user->resigned_month = !empty($before['resigned_month']) ? (int)$before['resigned_month'] : null;
        $user->resigned_at = !empty($before['resigned_at']) ? Carbon::parse($before['resigned_at']) : null;
        $user->resign_reason = $before['resign_reason'] ?? null;

        $beforeRole = !empty($before['role']) ? trim((string)$before['role']) : null;
        if ($beforeRole && !$user->hasRole('Admin')) {
            Role::firstOrCreate(['name' => $beforeRole, 'guard_name' => 'sanctum']);
            $user->syncRoles([$beforeRole]);
        }
        $restoredRole = $user->roles()->first()?->name ?? ($beforeRole ?: $currentRole);

        $prevHint = $this->resolvePreviousActivePeriodHint($batch);
        $this->ruleService->appendUserPlotingHistory($user, [
            'event_type'   => 'import_rollback',
            'source'       => 'import_rollback',
            'from_jabatan' => $currentJabatan,
            'to_jabatan'   => $user->jabatan,
            'from_role'    => $currentRole,
            'to_role'      => $restoredRole,
            'period_label' => $batch->period_label,
            'notes'        => "Tarik Data Plotingan {$batch->period_label}: dikembalikan ke {$prevHint}{$reasonSuffix}",
            'changed_by'   => $actorName,
        ], false);

        $user->save();

        // Sinkronisasi CutiKuota secara low-impact (pertahankan pemakaian cuti/CTD/kehadiran)
        $this->restoreKuotasFromSnapshot($user, $before);

        $item->update([
            'rollback_status' => 'restored',
            'rollback_note'   => "Dikembalikan ke kondisi sebelum {$batch->period_label} (" . ($user->jabatan ?: 'Tanpa Layanan') . " · {$restoredRole}).",
        ]);
        return 'restored';
    }

    private function restoreKuotasFromSnapshot(User $user, array $before): void
    {
        if (!$this->ruleService->isOperationalNakerUser($user)) {
            $this->ruleService->purgeUnusedKuotasForSupportUser($user);
            return;
        }

        $snapshotKuotas = collect($before['kuotas'] ?? [])->keyBy('tahun');
        $existingKuotas = CutiKuota::where('user_id', $user->id)->get();

        foreach ($existingKuotas as $kuota) {
            $snap = $snapshotKuotas->get((int)$kuota->tahun);
            if ($snap) {
                $kuota->layanan = $snap['layanan'] ?? $user->jabatan;
                $kuota->gender = $snap['gender'] ?? $user->gender;
                $kuota->join_date = $snap['join_date'] ?? null;
                $kuota->finger_id = $snap['finger_id'] ?? null;
                $kuota->team_leader = $snap['team_leader'] ?? null;
                $kuota->is_resigned = (bool)($snap['is_resigned'] ?? false);
                $kuota->resigned_year = $snap['resigned_year'] ?? null;
                $kuota->resigned_month = $snap['resigned_month'] ?? null;
                $kuota->save();
                $this->ruleService->ensureKuotaForNaker($user->name, $user, $kuota->layanan, (int)$kuota->tahun);
            } else {
                // Kuota belum ada sebelum upload; pertahankan jika sudah ada transaksi, hapus jika masih kosong
                if ((int)$kuota->cuti_diambil === 0 && (int)$kuota->total_ctd === 0 && $kuota->custom_hak_cuti === null) {
                    $kuota->delete();
                } else {
                    $kuota->layanan = $user->jabatan;
                    $kuota->gender = $user->gender;
                    $kuota->join_date = $user->join_date;
                    $kuota->finger_id = $user->finger_id;
                    $kuota->team_leader = $user->team_leader;
                    $kuota->is_resigned = (bool)($user->resigned_year && $user->resigned_month);
                    $kuota->resigned_year = $user->resigned_year;
                    $kuota->resigned_month = $user->resigned_month;
                    $kuota->save();
                }
            }
        }
    }

    private function previousMonthYear(int $tahun, int $bulan): array
    {
        if ($bulan <= 1) {
            return [$tahun - 1, 12];
        }
        return [$tahun, $bulan - 1];
    }

    private function resolvePreviousActivePeriodHint(UserImportBatch $batch): string
    {
        $prevBatch = UserImportBatch::where('status', 'active')
            ->where('id', '<', $batch->id)
            ->orderByDesc('id')
            ->first();

        if ($prevBatch) {
            return "data {$prevBatch->period_label} (Upload #{$prevBatch->id})";
        }

        [$py, $pm] = $this->previousMonthYear((int)$batch->tahun, (int)$batch->bulan);
        return 'data sebelum ' . $batch->period_label . ' (periode ' . $this->ruleService->formatMonthYearLabel($py, $pm) . ')';
    }
}
