<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiLabul;
use App\Models\CutiRequest;
use App\Models\User;
use App\Services\CutiRuleService;
use App\Services\FinalScheduleImportService;
use App\Services\ImageCompressionService;
use App\Services\LabulImportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CutiController extends Controller
{
    private const QUOTA_CUTI_TYPES = ['CUTI_TAHUNAN', 'CTD', 'CTSK_MELAHIRKAN', 'CTSK_MENIKAH'];
    private const CTSK_TYPES = ['CTSK_MELAHIRKAN', 'CTSK_MENIKAH'];
    private const AGENT_SUBMISSION_TYPES = ['CUTI_TAHUNAN', 'REQ_OFF', 'CTSK_MELAHIRKAN', 'CTSK_MENIKAH'];
    private const ALL_REQUEST_TYPES = ['REQ_OFF', 'CUTI_TAHUNAN', 'CTD', 'CTSK_MELAHIRKAN', 'CTSK_MENIKAH'];

    public function __construct(
        private CutiRuleService $ruleService,
        private FinalScheduleImportService $finalScheduleImportService,
        private LabulImportService $labulService,
        private ImageCompressionService $imageCompressionService
    ) {
    }

    private function isRequestOwnedByUser(CutiRequest $cutiRequest, User $user): bool
    {
        if ($cutiRequest->user_id && (int)$cutiRequest->user_id === (int)$user->id) {
            return true;
        }
        $normUser = $this->normalizeName($user->name);
        return $normUser !== '' && $normUser === $this->normalizeName($cutiRequest->nama);
    }

    private function applyRequestTypeFilter($query, ?string $rawType): void
    {
        $filterType = strtoupper(trim((string)$rawType));
        if ($filterType === '') {
            return;
        }
        if ($filterType === 'CTSK') {
            $query->whereIn('request_type', self::CTSK_TYPES);
        } elseif ($filterType === 'CUTI_ALL') {
            $query->whereIn('request_type', self::QUOTA_CUTI_TYPES);
        } elseif ($filterType === 'CUTI_EVIDENCE') {
            $query->whereIn('request_type', ['CUTI_TAHUNAN', 'CTSK_MELAHIRKAN', 'CTSK_MENIKAH', 'CTD']);
        } elseif (str_contains($filterType, ',')) {
            $types = array_values(array_filter(array_map('trim', explode(',', $filterType))));
            if (!empty($types)) {
                $query->whereIn('request_type', $types);
            }
        } else {
            $query->where('request_type', $filterType);
        }
    }

    private function applyPeriodScopeFilter($query, ?int $tahun, ?int $bulan): void
    {
        if (!$tahun || $tahun < 2020 || $tahun > 2050) {
            return;
        }
        if ($bulan && $bulan >= 1 && $bulan <= 12) {
            $pStart = sprintf('%04d-%02d-01', $tahun, $bulan);
            $pEnd = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth()->format('Y-m-d');
        } else {
            $pStart = sprintf('%04d-01-01', $tahun);
            $pEnd = sprintf('%04d-12-31', $tahun);
        }
        $query->whereDate('start_date', '<=', $pEnd)
              ->whereDate('end_date', '>=', $pStart);
    }

    private function isQuotaCutiType(?string $requestType): bool
    {
        return in_array($requestType, self::QUOTA_CUTI_TYPES, true);
    }

    private function isCtskType(?string $requestType): bool
    {
        return in_array($requestType, self::CTSK_TYPES, true);
    }

    private function mapMatrixTag(?string $requestType): string
    {
        return match ($requestType) {
            'REQ_OFF'                         => 'L',
            'CTD'                             => 'CTD',
            'CTSK_MELAHIRKAN', 'CTSK_MENIKAH' => 'CTSK',
            default                           => 'CUTI',
        };
    }

    private function isCutiManager(User $user): bool
    {
        return $user->hasRole('DC') || $user->hasRole('SPV') || $user->hasRole('Admin');
    }

    private function normalizeName(?string $name): string
    {
        return $this->ruleService->normalizeName($name);
    }

    private function currentWibYear(): int
    {
        return (int)Carbon::now('Asia/Jakarta')->year;
    }

    /**
     * Periode pengajuan Naker (WIB): wajib untuk bulan kalender berikutnya.
     * Contoh: Saat ini Desember 2026 -> periode pengajuan aktif = Januari 2027 (2027-01-01 s/d 2027-01-31).
     *
     * @return array{year: int, month: int, start_date: string, end_date: string, label: string, current_month_label: string}
     */
    private function getSubmissionPeriodWib(): array
    {
        $nowWib = Carbon::now('Asia/Jakarta');
        $nextMonthStart = $nowWib->copy()->startOfMonth()->addMonth();
        $nextMonthEnd = $nextMonthStart->copy()->endOfMonth();
        $rules = $this->ruleService->getRules();
        $window = $this->ruleService->evaluateSubmissionWindow($rules, $nowWib);

        $monthNamesId = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        return [
            'year'                => (int)$nextMonthStart->year,
            'month'               => (int)$nextMonthStart->month,
            'start_date'          => $nextMonthStart->format('Y-m-d'),
            'end_date'            => $nextMonthEnd->format('Y-m-d'),
            'label'               => ($monthNamesId[(int)$nextMonthStart->month] ?? '') . ' ' . $nextMonthStart->year,
            'current_year'        => (int)$nowWib->year,
            'current_month'       => (int)$nowWib->month,
            'current_month_label' => ($monthNamesId[(int)$nowWib->month] ?? '') . ' ' . $nowWib->year,
            'current_month_start' => $nowWib->copy()->startOfMonth()->format('Y-m-d'),
            'current_month_end'   => $nowWib->copy()->endOfMonth()->format('Y-m-d'),
            'today_wib'           => $nowWib->format('Y-m-d'),
            'current_day_wib'     => $window['today_day'],
            'window_start_day'    => $window['start_day'],
            'window_end_day'      => $window['end_day'],
            'window_mode'         => $window['mode'],
            'window_is_open'      => $window['is_open'],
            'window_in_schedule'  => $window['in_scheduled_day'],
            'window_date_range'   => $window['date_range_label'],
            'window_status_text'  => $window['status_text'],
        ];
    }

    private function resolveRequestYear(Request $request, ?int $fallback = null): int
    {
        $default = $fallback ?? $this->currentWibYear();
        $yr = (int)$request->input('tahun', $default);
        if ($yr < 2020 || $yr > 2050) {
            return $default;
        }
        return $yr;
    }

    /**
     * Kelompokkan tanggal YYYY-MM-DD per tahun kalender.
     *
     * @param string[] $dates
     * @return array<int, string[]>
     */
    private function groupDatesByYear(array $dates): array
    {
        $grouped = [];
        foreach ($dates as $d) {
            if (empty($d)) continue;
            $ts = strtotime((string)$d);
            if ($ts === false) continue;
            $y = (int)date('Y', $ts);
            $grouped[$y][] = date('Y-m-d', $ts);
        }
        ksort($grouped);
        return $grouped;
    }

    /**
     * Sinkronkan atribut identitas/masa kerja ke baris kuota tahun berjalan & masa depan untuk naker yang sama.
     */
    private function syncSiblingKuotaFields(CutiKuota $sourceKuota, array $fields, bool $recomputeQuota = false, ?array $rules = null): void
    {
        $norm = $this->normalizeName($sourceKuota->nama);
        $minYear = min($this->currentWibYear(), (int)$sourceKuota->tahun);

        $siblings = CutiKuota::where('id', '!=', $sourceKuota->id)
            ->where('tahun', '>=', $minYear)
            ->where(function ($q) use ($sourceKuota, $norm) {
                if ($sourceKuota->user_id) {
                    $q->where('user_id', $sourceKuota->user_id);
                    if ($norm !== '') {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                    }
                } elseif ($norm !== '') {
                    $q->whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            })
            ->get();

        foreach ($siblings as $sib) {
            foreach ($fields as $col => $val) {
                $sib->{$col} = $val;
            }
            if ($sourceKuota->user_id && !$sib->user_id) {
                $sib->user_id = $sourceKuota->user_id;
            }
            if ($recomputeQuota) {
                $r = $rules ?? $this->ruleService->getRules();
                $eval = $this->ruleService->evaluateKuota($sib, $r);
                $expectedHak = (int)$eval['hak_cuti'];
                $diambil = max(0, (int)$sib->cuti_diambil);
                $expectedSisa = max(0, $expectedHak - $diambil);
                $status = $this->ruleService->computeStatusLabel($eval['eligible'], $expectedSisa);
                $sib->hak_cuti = $expectedHak;
                $sib->sisa_cuti = $expectedSisa;
                $sib->status_cuti = $status;
                $sib->keterangan = $status;
            }
            $sib->save();
        }
    }

    private function ensureKuotaForNaker(string $nama, ?User $hintUser = null, ?string $layanan = null, ?int $tahun = null): CutiKuota
    {
        return $this->ruleService->ensureKuotaForNaker($nama, $hintUser, $layanan, $tahun ?? $this->currentWibYear());
    }

    private function syncOperationalUsersKuota(?int $tahun = null): void
    {
        $this->ruleService->syncAllKuotas($tahun ?? $this->currentWibYear());
    }

    private function buildMonthCountMap(array $dates): array
    {
        $monthNames = ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
        $map = [];
        foreach ($dates as $d) {
            if (empty($d)) continue;
            $ts = strtotime((string)$d);
            if ($ts === false) continue;
            $mIdx = (int)date('n', $ts) - 1;
            $mName = $monthNames[$mIdx] ?? null;
            if ($mName) {
                $map[$mName] = ($map[$mName] ?? 0) + 1;
            }
        }
        return $map;
    }

    private function extractRequestDates(CutiRequest $req, bool $preferApproved = true): array
    {
        $dates = [];
        if ($preferApproved && !empty($req->dates_approved)) {
            $dates = (array)$req->dates_approved;
        } elseif (!empty($req->dates_requested)) {
            $dates = (array)$req->dates_requested;
        } elseif ($req->start_date && $req->end_date) {
            $s = Carbon::parse($req->start_date);
            $e = Carbon::parse($req->end_date);
            for ($curr = $s->copy(); $curr->lte($e); $curr->addDay()) {
                $dates[] = $curr->format('Y-m-d');
            }
        }
        return array_values(array_filter(array_map('strval', $dates)));
    }

    private function applyKuotaDelta(CutiKuota $kuota, int $deltaDays, int $deltaCtd = 0, array $monthDiffMap = []): void
    {
        $rules = $this->ruleService->getRules();
        $eval = $this->ruleService->evaluateKuota($kuota, $rules);
        $hakCuti = (int)$eval['hak_cuti'];

        $kuota->hak_cuti = $hakCuti;
        $kuota->cuti_diambil = max(0, (int)$kuota->cuti_diambil + $deltaDays);
        $kuota->sisa_cuti = max(0, $hakCuti - $kuota->cuti_diambil);
        $kuota->total_ctd = max(0, (int)$kuota->total_ctd + $deltaCtd);
        $kuota->status_cuti = $this->ruleService->computeStatusLabel($eval['eligible'], $kuota->sisa_cuti);
        $kuota->keterangan = $kuota->status_cuti;

        if (!empty($monthDiffMap)) {
            $usage = $kuota->monthly_usage ?? [];
            foreach ($monthDiffMap as $mName => $diff) {
                if ($diff === 0) continue;
                $current = (isset($usage[$mName]) && is_numeric($usage[$mName])) ? (int)$usage[$mName] : 0;
                $usage[$mName] = max(0, $current + $diff);
            }
            $kuota->monthly_usage = $usage;
        }

        $kuota->save();
    }

    private function getDailyCutiQuotaForLayanan(string $layanan, int $tahun, array $dates = [], ?string $excludeNormNama = null): array
    {
        $layananLabel = trim($layanan);
        $normLayanan = $this->normalizeName($layananLabel);
        $nowWib = Carbon::now('Asia/Jakarta');
        $checkYear = $tahun;
        $checkMonth = (int)$nowWib->month;
        if (!empty($dates)) {
            $firstDt = Carbon::parse((string)$dates[0]);
            $checkYear = (int)$firstDt->year;
            $checkMonth = (int)$firstDt->month;
        } elseif ($tahun > (int)$nowWib->year) {
            $checkMonth = 1;
        }

        // Hitung jumlah unik naker aktif pada layanan target (keluarkan naker yang sudah resign untuk periode target)
        $uniqueNakers = [];
        if ($normLayanan !== '') {
            $kuotaRows = CutiKuota::where('tahun', $tahun)
                ->whereRaw('LOWER(TRIM(layanan)) = ?', [$normLayanan])
                ->get(['nama', 'is_resigned', 'resigned_year', 'resigned_month']);
            foreach ($kuotaRows as $kr) {
                $n = $this->normalizeName($kr->nama);
                if ($n !== '' && !$this->ruleService->isPeriodAfterResign($checkYear, $checkMonth, $kr->resigned_year, $kr->resigned_month)) {
                    $uniqueNakers[$n] = true;
                }
            }

            $userRows = User::whereRaw('LOWER(TRIM(jabatan)) = ?', [$normLayanan])
                ->get(['name', 'resigned_year', 'resigned_month']);
            foreach ($userRows as $ur) {
                $n = $this->normalizeName($ur->name);
                if ($n === '') {
                    continue;
                }
                if ($this->ruleService->isPeriodAfterResign($checkYear, $checkMonth, $ur->resigned_year, $ur->resigned_month)) {
                    unset($uniqueNakers[$n]);
                    continue;
                }
                $uniqueNakers[$n] = true;
            }
        }

        $totalNaker = max(1, count($uniqueNakers));
        // Hitung batas kuota cuti harian per layanan berdasarkan setting aktif (AUTO_RATIO / FIXED / UNLIMITED / override layanan)
        $limitInfo = $this->ruleService->resolveDailyQuotaLimit($layananLabel, $totalNaker);
        $isUnlimited = !empty($limitInfo['is_unlimited']);
        $maxDaily = $limitInfo['max_daily'];

        $dates = array_values(array_unique(array_filter(array_map('strval', $dates))));
        sort($dates);

        $byDate = [];
        foreach ($dates as $d) {
            $byDate[$d] = [
                'used'         => 0,
                'max'          => $maxDaily,
                'remaining'    => $isUnlimited ? null : $maxDaily,
                'is_full'      => false,
                'is_unlimited' => $isUnlimited,
            ];
        }

        if (empty($dates) || $normLayanan === '') {
            return [
                'layanan'        => $layananLabel,
                'total_naker'    => $totalNaker,
                'max_daily_cuti' => $maxDaily,
                'mode'           => $limitInfo['mode'],
                'is_unlimited'   => $isUnlimited,
                'has_override'   => $limitInfo['has_override'],
                'rule_label'     => $limitInfo['rule_label'],
                'by_date'        => $byDate,
            ];
        }

        $minDate = $dates[0];
        $maxDate = end($dates);

        $activeCutiReqs = CutiRequest::whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->whereIn('request_type', self::QUOTA_CUTI_TYPES)
            ->whereDate('start_date', '<=', $maxDate)
            ->whereDate('end_date', '>=', $minDate)
            ->get();

        $dateLookup = array_flip($dates);
        $occupiedNakersByDate = [];

        foreach ($activeCutiReqs as $req) {
            $reqNorm = $this->normalizeName($req->nama);
            if ($reqNorm === '' || ($excludeNormNama !== null && $reqNorm === $excludeNormNama)) {
                continue;
            }
            $reqNormLay = $this->normalizeName($req->layanan);
            $belongsToLayanan = ($reqNormLay === $normLayanan) || isset($uniqueNakers[$reqNorm]);
            if (!$belongsToLayanan) {
                continue;
            }

            $preferApp = ($req->status !== 'PENDING');
            foreach ($this->extractRequestDates($req, $preferApp) as $dStr) {
                if (isset($dateLookup[$dStr])) {
                    $occupiedNakersByDate[$dStr][$reqNorm] = true;
                }
            }
        }

        foreach ($dates as $d) {
            $used = isset($occupiedNakersByDate[$d]) ? count($occupiedNakersByDate[$d]) : 0;
            $remaining = $isUnlimited ? null : max(0, $maxDaily - $used);
            $byDate[$d] = [
                'used'         => $used,
                'max'          => $maxDaily,
                'remaining'    => $remaining,
                'is_full'      => $isUnlimited ? false : ($used >= $maxDaily),
                'is_unlimited' => $isUnlimited,
            ];
        }

        return [
            'layanan'        => $layananLabel,
            'total_naker'    => $totalNaker,
            'max_daily_cuti' => $maxDaily,
            'mode'           => $limitInfo['mode'],
            'is_unlimited'   => $isUnlimited,
            'has_override'   => $limitInfo['has_override'],
            'rule_label'     => $limitInfo['rule_label'],
            'by_date'        => $byDate,
        ];
    }

    /**
     * Endpoint cek kuota cuti harian (1/10 per layanan) untuk tanggal-tanggal di bulan target.
     */
    public function dailyQuota(Request $request): JsonResponse
    {
        $user = $request->user();
        $isManager = $this->isCutiManager($user);
        $period = $this->getSubmissionPeriodWib();

        $month = max(1, min(12, (int)$request->input('month', $period['month'])));
        $year = max(2020, min(2050, (int)$request->input('year', $period['year'])));

        $targetLayanan = '';
        $excludeNormNama = null;
        if ($isManager) {
            $targetLayanan = trim((string)$request->input('layanan', ''));
            $reqNama = trim((string)$request->input('nama', ''));
            if ($targetLayanan === '' && $reqNama !== '') {
                $targetUser = $this->ruleService->resolveMatchedUser($reqNama);
                $kuotaRow = $this->ensureKuotaForNaker($reqNama, $targetUser, null, $year);
                $targetLayanan = trim((string)$kuotaRow->layanan);
            }
            if ($reqNama !== '') {
                $excludeNormNama = $this->normalizeName($reqNama);
            }
        }

        if ($targetLayanan === '') {
            if ($this->ruleService->isOperationalNakerUser($user)) {
                $selfKuota = $this->ensureKuotaForNaker($user->name, $user, null, $year);
                $targetLayanan = trim((string)($selfKuota->layanan ?: $this->ruleService->resolveUserLayanan($user)));
            }
            $excludeNormNama = $excludeNormNama ?? $this->normalizeName($user->name);
        }

        if ($targetLayanan === '') {
            return response()->json([
                'layanan'        => '',
                'total_naker'    => 0,
                'max_daily_cuti' => 0,
                'mode'           => 'UNLIMITED',
                'is_unlimited'   => true,
                'has_override'   => false,
                'rule_label'     => 'Akun Support (Tanpa Layanan)',
                'year'           => $year,
                'month'          => $month,
                'dates'          => [],
            ]);
        }

        $daysInMonth = Carbon::createFromDate($year, $month, 1)->daysInMonth;
        $dates = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $d);
        }

        $result = $this->getDailyCutiQuotaForLayanan($targetLayanan, $year, $dates, $excludeNormNama);

        return response()->json([
            'layanan'        => $result['layanan'],
            'total_naker'    => $result['total_naker'],
            'max_daily_cuti' => $result['max_daily_cuti'],
            'mode'           => $result['mode'],
            'is_unlimited'   => $result['is_unlimited'],
            'has_override'   => $result['has_override'],
            'rule_label'     => $result['rule_label'],
            'year'           => $year,
            'month'          => $month,
            'dates'          => $result['by_date'],
        ]);
    }

    private function getTeamLeaderOptions(?int $tahun = null): array
    {
        $fromUsers = User::query()
            ->where(function ($q) {
                $q->where('jabatan', 'LIKE', '%TEAM LEADER%')
                  ->orWhere('jabatan', 'LIKE', '%KOORDINATOR%');
            })
            ->pluck('name')
            ->all();

        $kuotaQuery = CutiKuota::query()
            ->whereNotNull('team_leader')
            ->where('team_leader', '!=', '');
        if ($tahun !== null) {
            $kuotaQuery->where('tahun', $tahun);
        }
        $fromKuotas = $kuotaQuery->pluck('team_leader')->all();

        return collect(array_merge($fromUsers, $fromKuotas))
            ->map(fn($n) => trim((string)$n))
            ->filter(fn($n) => $n !== '')
            ->unique(fn($n) => strtolower($n))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Rekap Saldo & Riwayat Cuti Tahunan (multi-tahun).
     */
    public function rekap(Request $request): JsonResponse
    {
        $user = $request->user();
        $tahun = $this->resolveRequestYear($request);
        $this->syncOperationalUsersKuota($tahun);

        $isManager = $this->isCutiManager($user);
        $normUser = $this->normalizeName($user->name);

        // Pastikan user non-Admin yang bukan pengelola tetap bisa melihat kuotanya sendiri
        $myKuota = CutiKuota::with('user')->where('tahun', $tahun)
            ->where(function ($q) use ($user, $normUser) {
                $q->where('user_id', $user->id);
                if ($normUser !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normUser]);
                }
            })
            ->first();

        $query = CutiKuota::with('user')->where('tahun', $tahun);
        $allQuery = CutiKuota::query()->where('tahun', $tahun);

        if (!$isManager) {
            $scopeSelf = function ($q) use ($user, $normUser) {
                $q->where('user_id', $user->id);
                if ($normUser !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normUser]);
                }
            };
            $query->where($scopeSelf);
            $allQuery->where($scopeSelf);
        }

        if ($request->filled('search')) {
            $q = trim($request->input('search'));
            $query->where(function ($b) use ($q) {
                $b->where('nama', 'LIKE', "%{$q}%")
                  ->orWhere('layanan', 'LIKE', "%{$q}%");
            });
        }

        if ($request->filled('layanan')) {
            $query->where('layanan', $request->input('layanan'));
        }

        $excludeCtd = $request->boolean('exclude_ctd', false) && !$request->filled('request_type');
        if ($excludeCtd) {
            $query->where('request_type', '!=', 'CTD');
        }

        if ($request->filled('status')) {
            $st = $request->input('status');
            if ($st === 'hampir_habis') {
                $query->where('hak_cuti', '>', 0)->where('sisa_cuti', '<=', 2);
            } elseif ($st === 'aman') {
                $query->where('hak_cuti', '>', 0)->where('sisa_cuti', '>', 2);
            } elseif ($st === 'belum_memenuhi') {
                $query->where('hak_cuti', '<=', 0);
            }
        }

        $rules = $this->ruleService->getRules();
        $nowWib = Carbon::now('Asia/Jakarta');

        // Pastikan query utama hanya menyertakan kuota naker operasional (bukan dummy/support tanpa layanan)
        $nonOperationalKuotaIds = [];
        $allRaw = $allQuery->with('user')->get();
        $eliminatedKuotaIds = [];
        $mutatedKuotaIds = [];
        $activeList = collect();
        $resignedList = collect();

        foreach ($allRaw as $rowK) {
            if (!$this->ruleService->isOperationalKuota($rowK, $rowK->user)) {
                $nonOperationalKuotaIds[] = $rowK->id;
                continue;
            }
            $isElim = $this->ruleService->isKuotaEliminatedForMonitoringYear($rowK, $rowK->user, $tahun, $nowWib);
            $hist = is_array($rowK->user?->ploting_history) ? $rowK->user->ploting_history : [];
            $hasMutation = false;
            foreach ($hist as $h) {
                $ev = strtolower((string)($h['event_type'] ?? ''));
                if (in_array($ev, ['layanan_changed', 'role_changed', 'role_and_layanan_changed', 'resign'], true)
                    || (!empty($h['from_jabatan']) && !empty($h['to_jabatan']) && strcasecmp((string)$h['from_jabatan'], (string)$h['to_jabatan']) !== 0)) {
                    $hasMutation = true;
                    break;
                }
            }
            if ($hasMutation) {
                $mutatedKuotaIds[] = $rowK->id;
            }
            if ($isElim) {
                $eliminatedKuotaIds[] = $rowK->id;
                $resignedList->push($rowK);
            } else {
                $activeList->push($rowK);
            }
        }

        if (!empty($nonOperationalKuotaIds)) {
            $query->whereNotIn('id', $nonOperationalKuotaIds);
        }

        $elig = $request->input('eligibility');
        $includeResigned = $request->boolean('include_resigned', false);

        if ($elig === 'resigned') {
            if (empty($eliminatedKuotaIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('id', $eliminatedKuotaIds);
            }
        } elseif ($elig === 'mutated') {
            if (!$includeResigned && !empty($eliminatedKuotaIds)) {
                $query->whereNotIn('id', $eliminatedKuotaIds);
            }
            if (empty($mutatedKuotaIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('id', $mutatedKuotaIds);
            }
        } else {
            if (!$includeResigned && !empty($eliminatedKuotaIds)) {
                $query->whereNotIn('id', $eliminatedKuotaIds);
            }
            if ($request->filled('eligibility')) {
                if ($elig === 'missing_tmt') {
                    $query->whereNull('join_date');
                } elseif ($elig === 'eligible') {
                    $query->where('hak_cuti', '>', 0);
                } elseif ($elig === 'ineligible') {
                    $query->where('hak_cuti', '<=', 0);
                } elseif ($elig === 'custom') {
                    $query->whereNotNull('custom_hak_cuti')
                        ->where('custom_hak_cuti', '!=', (int)$rules['annual_quota'])
                        ->where('hak_cuti', '>', 0);
                } elseif ($elig === 'standar') {
                    $query->where('hak_cuti', '>', 0)->whereNull('custom_hak_cuti')->where('is_below_min_tenure', false);
                }
            }
        }

        $all = $activeList;
        $totalNaker = $all->count();
        $totalHak = $all->sum('hak_cuti');
        $totalDiambil = $all->sum('cuti_diambil');
        $totalSisa = $all->sum('sisa_cuti');
        $ineligibleRows = $all->filter(fn($c) => (int)$c->hak_cuti <= 0 || $c->is_below_min_tenure);
        $ineligibleCount = $ineligibleRows->count();
        $eligibleCount = $totalNaker - $ineligibleCount;
        $customCount = $all->filter(fn($c) => $c->custom_hak_cuti !== null && (int)$c->hak_cuti > 0 && (int)$c->custom_hak_cuti !== (int)$rules['annual_quota'])->count();
        $missingTmtCount = $all->filter(fn($c) => empty($c->join_date))->count();
        $hampirHabis = $all->filter(fn($c) => (int)$c->hak_cuti > 0 && $c->sisa_cuti <= 2)->count();
        $aman = $all->filter(fn($c) => (int)$c->hak_cuti > 0 && $c->sisa_cuti > 2)->count();
        $totalCtd = $all->sum('total_ctd');
        $mutatedCount = $all->filter(fn($c) => in_array($c->id, $mutatedKuotaIds, true))->count();

        // Gabungkan daftar naker resign yg tereliminasi pada tahun target (baik yg punya baris kuota tahun ini maupun belum dibuatkan baris tahun depan)
        $resignedDecoratedMap = [];
        foreach ($resignedList as $rk) {
            $normRk = $this->normalizeName($rk->nama);
            $resignedDecoratedMap[$normRk ?: ('k-' . $rk->id)] = $this->ruleService->decorateKuotaForApi($rk, $rules);
        }

        if ($isManager) {
            $seenActiveOrResignedNorms = $allRaw->map(fn($k) => $this->normalizeName($k->nama))->filter()->flip()->all();
            $checkPeriodMonth = ($tahun > (int)$nowWib->year) ? 1 : (int)$nowWib->month;
            $checkPeriodYear = ($tahun > (int)$nowWib->year) ? $tahun : (int)$nowWib->year;

            $resignedUsers = User::whereNotNull('resigned_year')
                ->whereNotNull('resigned_month')
                ->get();
            foreach ($resignedUsers as $ru) {
                $normRu = $this->normalizeName($ru->name);
                if ($normRu === '' || isset($seenActiveOrResignedNorms[$normRu])) {
                    continue;
                }
                if (!$this->ruleService->isOperationalNakerUser($ru)) {
                    continue;
                }
                if (!$this->ruleService->isPeriodAfterResign($checkPeriodYear, $checkPeriodMonth, $ru->resigned_year, $ru->resigned_month)) {
                    continue;
                }
                $history = is_array($ru->ploting_history) ? array_values($ru->ploting_history) : [];
                $rev = array_reverse($history);
                $resMeta = $this->ruleService->resolveResignMetadata($ru);
                $resignedDecoratedMap[$normRu] = [
                    'id'                     => null,
                    'kuota_id'               => null,
                    'user_id'                => $ru->id,
                    'nama'                   => $ru->name,
                    'gender'                 => $this->ruleService->normalizeGender($ru->gender),
                    'layanan'                => $ru->jabatan,
                    'finger_id'              => $ru->finger_id,
                    'team_leader'            => $ru->team_leader,
                    'join_date'              => $ru->join_date?->format('Y-m-d'),
                    'username_sip'           => $this->ruleService->resolveUsernameSip($ru, $ru->name),
                    'level'                  => $this->ruleService->resolveLevel((string)$ru->jabatan),
                    'tahun'                  => $tahun,
                    'hak_cuti'               => 0,
                    'cuti_diambil'           => 0,
                    'sisa_cuti'              => 0,
                    'eligible_cuti'               => false,
                    'eligible_cuti_attendance'    => false,
                    'eligible_req_off_attendance' => false,
                    'eligible_cuti_tahunan'       => false,
                    'eligible_req_off'            => false,
                    'is_resigned'            => $resMeta['is_resigned'],
                    'eliminated_now'         => $resMeta['eliminated_now'],
                    'resign_category'        => $resMeta['resign_category'],
                    'resign_reason'          => $resMeta['resign_reason'],
                    'effective_date'         => $resMeta['effective_date'],
                    'resigned_year'          => $resMeta['resigned_year'],
                    'resigned_month'         => $resMeta['resigned_month'],
                    'resign_effective_label' => $resMeta['resign_effective_label'],
                    'mutation_count'         => count($history),
                    'latest_mutation'        => $rev[0] ?? null,
                    'ploting_history_preview'=> array_slice($rev, 0, 5),
                ];
            }
        }

        $resignedDecoratedList = collect(array_values($resignedDecoratedMap))
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
        $resignedCount = count($resignedDecoratedList);

        // Available layanans for filtering (dari naker aktif)
        $layanans = $all->pluck('layanan')->filter(fn($l) => !empty($l) && !str_starts_with(trim($l), '='))->unique()->sort()->values();

        // Pagination
        $perPage = (int)$request->input('per_page', 15);
        if ($perPage <= 0) $perPage = 15;

        $submissionPeriod = $this->getSubmissionPeriodWib();
        $referenceLabulSummary = $this->labulService->getLatestLabulSummaryBeforePeriod(
            (int)$submissionPeriod['year'],
            (int)$submissionPeriod['month']
        );
        $periodEntriesMap = $this->labulService->getLatestEntriesMapBeforePeriod(
            (int)$submissionPeriod['year'],
            (int)$submissionPeriod['month']
        );
        $strictPeriodScope = CutiLabul::exists();

        if ($elig === 'resigned' && $isManager) {
            $searchQ = strtolower(trim((string)$request->input('search', '')));
            $layFilter = strtolower(trim((string)$request->input('layanan', '')));
            $filteredRes = collect($resignedDecoratedList)->filter(function ($row) use ($searchQ, $layFilter) {
                if ($layFilter !== '' && strtolower(trim((string)($row['layanan'] ?? ''))) !== $layFilter) {
                    return false;
                }
                if ($searchQ !== '') {
                    $hay = strtolower(($row['nama'] ?? '') . ' ' . ($row['layanan'] ?? ''));
                    if (!str_contains($hay, $searchQ)) {
                        return false;
                    }
                }
                return true;
            })->values();

            $pageNum = max(1, (int)$request->input('page', 1));
            $totalRes = $filteredRes->count();
            $lastResPage = max(1, (int)ceil($totalRes / $perPage));
            $pageSlice = $filteredRes->slice(($pageNum - 1) * $perPage, $perPage)->values()->all();

            $decoratedItems = $pageSlice;
            $respCurrentPage = $pageNum;
            $respLastPage = $lastResPage;
            $respTotal = $totalRes;
            $respPerPage = $perPage;
        } else {
            $items = $query->orderBy('nama', 'asc')->paginate($perPage);
            $decoratedItems = collect($items->items())
                ->map(fn($k) => $this->ruleService->decorateKuotaForApi(
                    $k,
                    $rules,
                    null,
                    $this->labulService->pickEntryForKuota($k, $periodEntriesMap),
                    $strictPeriodScope
                ))
                ->values()
                ->all();
            $respCurrentPage = $items->currentPage();
            $respLastPage = $items->lastPage();
            $respTotal = $items->total();
            $respPerPage = $items->perPage();
        }

        $ineligibleList = $ineligibleRows->sortBy('nama')
            ->map(fn($k) => $this->ruleService->decorateKuotaForApi(
                $k,
                $rules,
                null,
                $this->labulService->pickEntryForKuota($k, $periodEntriesMap),
                $strictPeriodScope
            ))
            ->values()
            ->all();

        $myKuotaEntry = $myKuota ? $this->labulService->pickEntryForKuota($myKuota, $periodEntriesMap) : null;

        return response()->json([
            'summary' => [
                'total_naker'         => $totalNaker,
                'total_hak_cuti'      => $totalHak,
                'total_cuti_diambil'  => $totalDiambil,
                'total_sisa_cuti'     => $totalSisa,
                'hampir_habis_count'  => $hampirHabis,
                'aman_count'          => $aman,
                'eligible_count'      => $eligibleCount,
                'ineligible_count'    => $ineligibleCount,
                'custom_count'        => $customCount,
                'missing_tmt_count'   => $missingTmtCount,
                'total_ctd'           => $totalCtd,
                'resigned_count'      => $resignedCount,
                'mutated_count'       => $mutatedCount,
            ],
            'tahun'             => $tahun,
            'submission_period' => $submissionPeriod,
            'latest_labul'      => $this->labulService->getLatestLabulSummary(),
            'reference_labul'   => $referenceLabulSummary,
            'rules'             => $rules,
            'ineligible_nakers' => $ineligibleList,
            'resigned_nakers'   => $isManager ? $resignedDecoratedList : [],
            'my_kuota'          => $myKuota ? $this->ruleService->decorateKuotaForApi($myKuota, $rules, null, $myKuotaEntry, $strictPeriodScope) : null,
            'layanans'          => $layanans,
            'team_leaders'      => $isManager ? $this->getTeamLeaderOptions($tahun) : [],
            'data'              => $decoratedItems,
            'current_page'      => $respCurrentPage,
            'last_page'         => $respLastPage,
            'total'             => $respTotal,
            'per_page'          => $respPerPage,
        ]);
    }

    /**
     * List Request Cuti & Request OFF.
     */
    public function listRequests(Request $request): JsonResponse
    {
        $user = $request->user();
        $isManager = $this->isCutiManager($user);
        $mineOnly = $request->boolean('mine', false);
        $norm = $this->normalizeName($user->name);

        $query = CutiRequest::with(['approver', 'user']);

        // Hanya DC / SPV / Admin yang dapat melihat semua permohonan; Naker lain (Agent, TS) atau mode ?mine=1 hanya melihat pengajuannya sendiri
        if (!$isManager || $mineOnly) {
            $query->where(function ($q) use ($user, $norm) {
                $q->where('user_id', $user->id);
                if ($norm !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            });
        }

        $excludeCtd = $request->boolean('exclude_ctd', false) && !$request->filled('request_type');
        if ($excludeCtd) {
            $query->where('request_type', '!=', 'CTD');
        }

        if ($request->filled('status')) {
            $st = $request->input('status');
            if ($st === 'APPROVED') {
                $query->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH']);
            } else {
                $query->where('status', $st);
            }
        }

        $filterTahun = $request->filled('tahun') ? (int)$request->input('tahun') : null;
        $filterBulan = $request->filled('bulan') ? (int)$request->input('bulan') : null;
        if ($filterTahun) {
            $this->applyPeriodScopeFilter($query, $filterTahun, $filterBulan);
        }

        if ($request->filled('request_type')) {
            $this->applyRequestTypeFilter($query, (string)$request->input('request_type'));
        }

        if ($request->filled('has_evidence')) {
            $evFlag = strtolower(trim((string)$request->input('has_evidence')));
            if (in_array($evFlag, ['1', 'true', 'yes', 'only'], true)) {
                $query->whereNotNull('evidence_path')->where('evidence_path', '!=', '');
            } elseif (in_array($evFlag, ['0', 'false', 'no', 'none'], true)) {
                $query->where(function ($b) {
                    $b->whereNull('evidence_path')->orWhere('evidence_path', '');
                });
            }
        }

        if ($request->filled('layanan')) {
            $query->where('layanan', $request->input('layanan'));
        }

        if ($request->filled('search')) {
            $q = trim($request->input('search'));
            $query->where(function ($b) use ($q) {
                $b->where('nama', 'LIKE', "%{$q}%")
                  ->orWhere('layanan', 'LIKE', "%{$q}%")
                  ->orWhere('alasan', 'LIKE', "%{$q}%")
                  ->orWhere('evidence_original_name', 'LIKE', "%{$q}%");
            });
        }

        $perPage = (int)$request->input('per_page', 20);
        if ($perPage <= 0) $perPage = 20;

        $requests = $query->orderBy('created_at', 'desc')->paginate($perPage);

        // Status counts for badge counters (mengikuti filter CTD atau non-CTD agar badge akurat)
        $countsQuery = CutiRequest::query();
        $filterType = strtoupper(trim((string)$request->input('request_type', '')));
        if ($filterType !== '') {
            $this->applyRequestTypeFilter($countsQuery, $filterType);
        } elseif ($excludeCtd) {
            $countsQuery->where('request_type', '!=', 'CTD');
        }
        if ($filterTahun) {
            $this->applyPeriodScopeFilter($countsQuery, $filterTahun, $filterBulan);
            if ($request->filled('layanan')) {
                $countsQuery->where('layanan', $request->input('layanan'));
            }
        }
        if (!$isManager || $mineOnly) {
            $countsQuery->where(function ($q) use ($user, $norm) {
                $q->where('user_id', $user->id);
                if ($norm !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            });
        }
        $allReqs = $countsQuery->get();

        $ctdPendingQuery = CutiRequest::where('request_type', 'CTD')->where('status', 'PENDING');
        if (!$isManager || $mineOnly) {
            $ctdPendingQuery->where(function ($q) use ($user, $norm) {
                $q->where('user_id', $user->id);
                if ($norm !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            });
        }
        $ctdPendingCount = $ctdPendingQuery->count();

        return response()->json([
            'data'              => $requests->items(),
            'current_page'      => $requests->currentPage(),
            'last_page'         => $requests->lastPage(),
            'total'             => $requests->total(),
            'per_page'          => $requests->perPage(),
            'ctd_pending_count' => $ctdPendingCount,
            'counts'            => [
                'pending'          => $allReqs->where('status', 'PENDING')->count(),
                'approved_sesuai'  => $allReqs->where('status', 'APPROVED_SESUAI')->count(),
                'approved_switch'  => $allReqs->where('status', 'APPROVED_SWITCH')->count(),
                'approved_total'   => $allReqs->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])->count(),
                'rejected'         => $allReqs->where('status', 'REJECTED')->count(),
                'cancelled'        => $allReqs->where('status', 'CANCELLED')->count(),
                'with_evidence'    => $allReqs->filter(fn ($r) => !empty($r->evidence_path))->count(),
                'without_evidence' => $allReqs->filter(fn ($r) => empty($r->evidence_path))->count(),
                'all'              => $allReqs->count(),
            ],
        ]);
    }

    /**
     * Submit Pengajuan Cuti / Request OFF (Alur 1: Data Mentah).
     */
    public function storeRequest(Request $request): JsonResponse
    {
        $isBatchItems = $request->has('items') && is_array($request->input('items'));

        if ($isBatchItems) {
            $request->validate([
                'nama'                         => ['required', 'string', 'max:255'],
                'layanan'                      => ['nullable', 'string', 'max:255'],
                'alasan'                       => ['required', 'string', 'max:1000'],
                'items'                        => ['required', 'array', 'min:1', 'max:4'],
                'items.*.request_type'         => ['required', 'string', 'in:' . implode(',', self::AGENT_SUBMISSION_TYPES)],
                'items.*.start_date'           => ['required', 'date'],
                'items.*.end_date'             => ['required', 'date', 'after_or_equal:items.*.start_date'],
                'items.*.dates_requested'      => ['nullable', 'array', 'max:120'],
                'items.*.dates_requested.*'    => ['date_format:Y-m-d'],
                'items.*.total_days'           => ['required', 'integer', 'min:1'],
                'items.*.evidence'             => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            ]);
            $rawItems = $request->input('items');
        } else {
            $request->validate([
                'nama'              => ['required', 'string', 'max:255'],
                'layanan'           => ['nullable', 'string', 'max:255'],
                'request_type'      => ['required', 'string', 'in:' . implode(',', self::AGENT_SUBMISSION_TYPES)],
                'start_date'        => ['required', 'date'],
                'end_date'          => ['required', 'date', 'after_or_equal:start_date'],
                'dates_requested'   => ['nullable', 'array', 'max:120'],
                'dates_requested.*' => ['date_format:Y-m-d'],
                'total_days'        => ['required', 'integer', 'min:1'],
                'alasan'            => ['required', 'string', 'max:1000'],
                'evidence'          => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            ]);
            $rawItems = [[
                'request_type'    => $request->input('request_type'),
                'start_date'      => $request->input('start_date'),
                'end_date'        => $request->input('end_date'),
                'dates_requested' => $request->input('dates_requested'),
                'total_days'      => $request->input('total_days'),
            ]];
        }

        $currentUser = $request->user();
        $isManager = $this->isCutiManager($currentUser);

        $namaInput = trim($request->input('nama'));
        $normNama = $this->normalizeName($namaInput);
        $normCurrent = $this->normalizeName($currentUser->name);

        // Non-DC (Agent / TS) hanya boleh mengajukan untuk akunnya sendiri
        if (!$isManager && $normNama !== $normCurrent) {
            return response()->json([
                'message' => 'Hanya role Desk Control (DC) yang dapat menginput permohonan atas nama naker lain. Anda hanya dapat mengajukan untuk akun sendiri.'
            ], 403);
        }

        if (!$isManager) {
            $namaInput = trim($currentUser->name);
            $normNama = $normCurrent;
        }

        $period = $this->getSubmissionPeriodWib();
        if (empty($period['window_is_open'])) {
            return response()->json([
                'message'           => $period['window_status_text'],
                'submission_period' => $period,
            ], 422);
        }

        $rules = $this->ruleService->getRules();
        $targetUser = $isManager ? $this->ruleService->resolveMatchedUser($namaInput) : $currentUser;
        $layananInput = trim((string)$request->input('layanan'));

        $preparedItems = [];
        $seenDatesInSubmission = [];
        $seenTypesInSubmission = [];
        $newCutiDaysByYear = [];
        $kuotaCacheByYear = [];
        $evalCacheByYear = [];
        $pendingDaysCacheByYear = [];

        foreach ($rawItems as $idx => $rawItem) {
            $reqType = (string)$rawItem['request_type'];
            $typeLabel = $this->getRequestTypeLabelId($reqType);

            if (isset($seenTypesInSubmission[$reqType])) {
                return response()->json([
                    'message' => "Jenis permohonan {$typeLabel} tidak boleh dipilih lebih dari satu kali dalam pengajuan yang sama."
                ], 422);
            }
            $seenTypesInSubmission[$reqType] = true;
            $dates = $rawItem['dates_requested'] ?? null;
            if (empty($dates)) {
                $start = Carbon::parse($rawItem['start_date']);
                $end = Carbon::parse($rawItem['end_date']);
                $spanDays = $start->diffInDays($end) + 1;
                if ($spanDays > 120) {
                    return response()->json([
                        'message' => "Rentang pengajuan tidak boleh melebihi 120 hari kalender (terpilih {$spanDays} hari)."
                    ], 422);
                }
                $dates = [];
                for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                    $dates[] = $d->format('Y-m-d');
                }
            } else {
                $dates = array_values(array_unique(array_filter(array_map('strval', $dates))));
                sort($dates);
            }

            if (!$this->isCtskType($reqType)) {
                $invalidDates = array_values(array_filter($dates, fn($d) => $d < $period['start_date'] || $d > $period['end_date']));
                if (empty($dates) || !empty($invalidDates)) {
                    $badDate = $invalidDates[0] ?? (string)$rawItem['start_date'];
                    return response()->json([
                        'message' => "Jadwal pengajuan Naker hanya dibuka untuk periode bulan depan ({$period['label']}: {$period['start_date']} s/d {$period['end_date']}). Tanggal {$badDate} tidak valid untuk pengajuan saat ini ({$period['current_month_label']}).",
                        'submission_period' => $period,
                    ], 422);
                }
            } elseif (empty($dates)) {
                return response()->json([
                    'message' => 'Minimal harus terdapat 1 tanggal pengajuan.',
                ], 422);
            }

            $maxTypeDays = match ($reqType) {
                'REQ_OFF', 'CUTI_TAHUNAN' => 2,
                'CTSK_MENIKAH' => 5,
                'CTSK_MELAHIRKAN' => 90,
                default => 2,
            };
            if (count($dates) > $maxTypeDays) {
                $unit = $this->isCtskType($reqType) ? 'hari kalender' : 'tanggal';
                return response()->json([
                    'message' => "{$typeLabel} maksimal {$maxTypeDays} {$unit} dalam satu pengajuan."
                ], 422);
            }

            // Cegah tanggal ganda antar item jenis permohonan dalam 1 kali kirim
            foreach ($dates as $d) {
                if (isset($seenDatesInSubmission[$d])) {
                    return response()->json([
                        'message' => "Tanggal {$d} dipilih pada lebih dari satu jenis permohonan dalam pengiriman yang sama. Pilih tanggal berbeda untuk masing-masing jenis."
                    ], 422);
                }
                $seenDatesInSubmission[$d] = true;
            }

            $targetYear = ($this->isCtskType($reqType) && !empty($dates))
                ? (int)date('Y', strtotime($dates[0]))
                : (int)$period['year'];

            if (!isset($kuotaCacheByYear[$targetYear])) {
                $kuotaYr = $this->ensureKuotaForNaker($namaInput, $targetUser, $layananInput ?: null, $targetYear);
                $kuotaCacheByYear[$targetYear] = $kuotaYr;
                $evalCacheByYear[$targetYear] = $this->ruleService->evaluateKuota($kuotaYr, $rules);
            }
            $kuota = $kuotaCacheByYear[$targetYear];
            $eval = $evalCacheByYear[$targetYear];

            $resYear = $targetUser?->resigned_year ?: $kuota->resigned_year;
            $resMonth = $targetUser?->resigned_month ?: $kuota->resigned_month;
            $checkMonth = !empty($dates) ? (int)date('n', strtotime($dates[0])) : (int)$period['month'];
            if ($this->ruleService->isPeriodAfterResign($targetYear, $checkMonth, $resYear, $resMonth)) {
                $effLabel = $this->ruleService->formatNextMonthLabel((int)$resYear, (int)$resMonth);
                return response()->json([
                    'message' => "{$kuota->nama} berstatus Resign (tereliminasi mulai {$effLabel}) sehingga tidak dapat mengajukan permohonan jadwal/cuti pada periode tersebut.",
                ], 422);
            }

            $totalDays = !empty($dates) ? count($dates) : (int)$rawItem['total_days'];
            $startDate = !empty($dates) ? $dates[0] : $rawItem['start_date'];
            $endDate = !empty($dates) ? end($dates) : $rawItem['end_date'];

            // Cegah tanggal bentrok dengan pengajuan aktif (menunggu / disetujui) milik naker yang sama
            $activeReqs = CutiRequest::whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
                ->where(function ($q) use ($kuota, $normNama) {
                    if ($kuota->user_id) {
                        $q->where('user_id', $kuota->user_id);
                        if ($normNama !== '') {
                            $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                        }
                    } elseif ($normNama !== '') {
                        $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                    }
                })
                ->whereDate('start_date', '<=', $endDate)
                ->whereDate('end_date', '>=', $startDate)
                ->get();
            foreach ($activeReqs as $existing) {
                $clash = array_values(array_intersect($dates, $this->extractRequestDates($existing, true)));
                if (!empty($clash)) {
                    return response()->json([
                        'message' => "Tanggal {$clash[0]} sudah memiliki pengajuan/jadwal lain untuk {$kuota->nama} (Req #{$existing->id}). Pilih tanggal yang berbeda."
                    ], 422);
                }
            }

            // Batasi total tanggal aktif REQ_OFF & CUTI_TAHUNAN maksimal 2 tanggal per periode bulan
            if (in_array($reqType, ['REQ_OFF', 'CUTI_TAHUNAN'], true)) {
                $existingSameTypeReqs = CutiRequest::where('request_type', $reqType)
                    ->whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
                    ->where(function ($q) use ($kuota, $normNama) {
                        if ($kuota->user_id) {
                            $q->where('user_id', $kuota->user_id);
                            if ($normNama !== '') {
                                $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                            }
                        } elseif ($normNama !== '') {
                            $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                        }
                    })
                    ->whereDate('start_date', '<=', $period['end_date'])
                    ->whereDate('end_date', '>=', $period['start_date'])
                    ->get();

                $existingTypeDates = [];
                foreach ($existingSameTypeReqs as $exReq) {
                    foreach ($this->extractRequestDates($exReq, true) as $exDate) {
                        if ($exDate >= $period['start_date'] && $exDate <= $period['end_date']) {
                            $existingTypeDates[$exDate] = true;
                        }
                    }
                }

                if ((count($existingTypeDates) + count($dates)) > 2) {
                    $alreadyCount = count($existingTypeDates);
                    return response()->json([
                        'message' => "Batas pengajuan {$typeLabel} pada periode {$period['label']} maksimal 2 tanggal (saat ini sudah terdapat {$alreadyCount} tanggal aktif)."
                    ], 422);
                }
            }

            // Cek kelayakan masa kerja minimal (default 1 tahun / 12 bulan) untuk tipe yang memotong kuota tahunan
            if ($this->isQuotaCutiType($reqType) && !$eval['eligible']) {
                return response()->json([
                    'message' => "Naker {$kuota->nama} belum memenuhi syarat minimal masa kerja {$rules['min_tenure_months']} bulan (1 tahun) untuk mengajukan cuti ({$eval['reason']})."
                ], 422);
            }

            $latestLabul = $this->labulService->findLatestEntryBeforePeriod(
                $kuota->nama,
                $kuota->user_id,
                (int)$period['year'],
                (int)$period['month']
            );
            $anyLabulExists = CutiLabul::exists();
            if ($latestLabul !== null) {
                $effectiveKhd = round((float)$latestLabul->kehadiran_pct, 2);
                $effectiveKtp = round((float)$latestLabul->ketepatan_hadir_pct, 2);
                $effectiveLate = (int)$latestLabul->total_late_minutes;
            } elseif ($anyLabulExists) {
                $effectiveKhd = 100.0;
                $effectiveKtp = 100.0;
                $effectiveLate = 0;
            } else {
                $effectiveKhd = round((float)($kuota->kehadiran_pct ?? 100.0), 2);
                $effectiveKtp = round((float)($kuota->ketepatan_hadir_pct ?? 100.0), 2);
                $effectiveLate = (int)($kuota->total_late_minutes ?? 0);
            }

            if ($reqType === 'REQ_OFF' && ($effectiveKhd < 100.0 || $effectiveKtp < 100.0)) {
                $refMonthName = $latestLabul
                    ? (LabulImportService::MONTH_NAMES_ID[(int)$latestLabul->bulan] ?? (string)$latestLabul->bulan)
                    : null;
                $refPeriodText = ($latestLabul && $refMonthName) ? " pada Labul {$refMonthName} {$latestLabul->tahun}" : '';
                return response()->json([
                    'message' => "Pengajuan Request OFF untuk {$kuota->nama} tidak dapat diproses karena Kehadiran ({$effectiveKhd}%) dan Ketepatan Hadir ({$effectiveKtp}%){$refPeriodText} harus 100%. Anda hanya dapat mengajukan Cuti Tahunan.",
                ], 422);
            }

            if ($reqType === 'REQ_OFF' && !$eval['eligible'] && !$rules['allow_req_off_below_tenure']) {
                return response()->json([
                    'message' => "Naker {$kuota->nama} belum memenuhi syarat minimal masa kerja {$rules['min_tenure_months']} bulan untuk mengajukan Request OFF ({$eval['reason']})."
                ], 422);
            }

            if ($reqType === 'CUTI_TAHUNAN') {
                if (!isset($pendingDaysCacheByYear[$targetYear])) {
                    $pendingReqs = CutiRequest::where('status', 'PENDING')
                        ->whereIn('request_type', self::QUOTA_CUTI_TYPES)
                        ->where(function ($q) use ($kuota, $normNama) {
                            if ($kuota->user_id) {
                                $q->where('user_id', $kuota->user_id);
                                if ($normNama !== '') {
                                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                                }
                            } else {
                                $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                            }
                        })
                        ->whereYear('end_date', '>=', $targetYear)
                        ->whereYear('start_date', '<=', $targetYear)
                        ->get();

                    $pendingCutiDays = 0;
                    foreach ($pendingReqs as $pReq) {
                        foreach ($this->extractRequestDates($pReq, false) as $pd) {
                            if ((int)date('Y', strtotime($pd)) === $targetYear) {
                                $pendingCutiDays++;
                            }
                        }
                    }
                    $pendingDaysCacheByYear[$targetYear] = $pendingCutiDays;
                }

                $pendingCutiDays = $pendingDaysCacheByYear[$targetYear];
                $cumulativeNewCuti = ($newCutiDaysByYear[$targetYear] ?? 0) + $totalDays;

                if ($kuota->sisa_cuti < $cumulativeNewCuti) {
                    return response()->json([
                        'message' => "Sisa kuota cuti tahun {$targetYear} tidak mencukupi. Sisa cuti {$kuota->nama} tahun {$targetYear} saat ini adalah {$kuota->sisa_cuti} hari (pengajuan butuh {$cumulativeNewCuti} hari)."
                    ], 422);
                }

                if (($kuota->sisa_cuti - $pendingCutiDays) < $cumulativeNewCuti) {
                    return response()->json([
                        'message' => "Total pengajuan cuti tahun {$targetYear} melebihi sisa kuota {$kuota->nama}. Sisa kuota: {$kuota->sisa_cuti} hari, sedang menunggu validasi: {$pendingCutiDays} hari (pengajuan baru: {$cumulativeNewCuti} hari)."
                    ], 422);
                }

                $newCutiDaysByYear[$targetYear] = $cumulativeNewCuti;

                // Validasi batas kuota cuti harian per layanan berdasarkan aturan setting aktif (berlaku semua role naker)
                $effectiveLayanan = trim((string)($kuota->layanan ?: $layananInput));
                if ($effectiveLayanan !== '') {
                    foreach ($this->groupDatesByYear($dates) as $yrKey => $yrDates) {
                        $dailyInfo = $this->getDailyCutiQuotaForLayanan($effectiveLayanan, (int)$yrKey, $yrDates, $normNama);
                        $fullDates = [];
                        foreach ($dailyInfo['by_date'] as $dStr => $slotStat) {
                            if (!empty($slotStat['is_full'])) {
                                $fullDates[] = $dStr;
                            }
                        }
                        if (!empty($fullDates)) {
                            $firstFull = $fullDates[0];
                            $stat = $dailyInfo['by_date'][$firstFull];
                            return response()->json([
                                'message'     => "Kuota CUTI tgl tsb Penuh ({$firstFull}: {$stat['used']}/{$stat['max']} naker untuk layanan {$dailyInfo['layanan']}). Batas maksimal cuti harian sudah terlampaui, silakan pilih tanggal lain.",
                                'full_dates'  => $fullDates,
                                'daily_quota' => $dailyInfo,
                            ], 422);
                        }
                    }
                }
            }

            $uploadedEvidence = $isBatchItems
                ? $request->file("items.{$idx}.evidence")
                : $request->file('evidence');

            $preparedItems[] = [
                'kuota'               => $kuota,
                'request_type'        => $reqType,
                'start_date'          => $startDate,
                'end_date'            => $endDate,
                'dates'               => $dates,
                'total_days'          => $totalDays,
                'kehadiran_pct'       => $effectiveKhd,
                'ketepatan_hadir_pct' => $effectiveKtp,
                'late_minutes'        => $effectiveLate,
                'evidence_file'       => $uploadedEvidence,
                'evidence_dir'        => "cuti-evidence/{$targetYear}/" . sprintf('%02d', $checkMonth),
            ];
        }

        $storedEvidencePaths = [];
        try {
            $createdRequests = DB::transaction(function () use ($preparedItems, $targetUser, $currentUser, $layananInput, $request, &$storedEvidencePaths) {
                $created = [];
                foreach ($preparedItems as $item) {
                    $kuota = $item['kuota'];
                    $evMeta = null;
                    if ($item['evidence_file'] instanceof \Illuminate\Http\UploadedFile) {
                        $evMeta = $this->imageCompressionService->storeEvidence($item['evidence_file'], $item['evidence_dir']);
                        $storedEvidencePaths[] = $evMeta['path'];
                    }

                    $created[] = CutiRequest::create([
                        'user_id'                     => $targetUser?->id ?? $kuota->user_id ?? $currentUser->id,
                        'nama'                        => $kuota->nama,
                        'layanan'                     => $layananInput ?: $kuota->layanan,
                        'request_type'                => $item['request_type'],
                        'start_date'                  => $item['start_date'],
                        'end_date'                    => $item['end_date'],
                        'dates_requested'             => $item['dates'],
                        'dates_approved'              => null,
                        'total_days'                  => $item['total_days'],
                        'alasan'                      => $request->input('alasan'),
                        'evidence_path'               => $evMeta['path'] ?? null,
                        'evidence_original_name'      => $evMeta['original_name'] ?? null,
                        'evidence_mime_type'          => $evMeta['mime_type'] ?? null,
                        'evidence_size'               => $evMeta['size'] ?? null,
                        'evidence_original_size'      => $evMeta['original_size'] ?? null,
                        'evidence_compression_engine' => $evMeta['engine'] ?? null,
                        'kehadiran_pct'               => $item['kehadiran_pct'],
                        'ketepatan_hadir_pct'         => $item['ketepatan_hadir_pct'],
                        'late_minutes'                => $item['late_minutes'],
                        'status'                      => 'PENDING',
                    ]);
                }
                return $created;
            });
        } catch (\Throwable $e) {
            foreach ($storedEvidencePaths as $p) {
                Storage::disk('public')->delete($p);
            }
            throw $e;
        }

        $count = count($createdRequests);
        return response()->json([
            'message' => $count > 1
                ? "{$count} permohonan (multi tipe) berhasil diajukan sekaligus dan sedang menunggu validasi Desk Control (DC)."
                : 'Permohonan cuti / request OFF berhasil diajukan dan sedang menunggu validasi Desk Control (DC).',
            'data'    => $createdRequests[0],
            'items'   => $createdRequests,
        ], 201);
    }

    /**
     * Hitung dan terapkan selisih kuota cuti tahunan per tahun saat status pengajuan berubah
     * (misal PENDING -> APPROVED, APPROVED -> SWITCH, atau APPROVED -> REJECTED/CANCELLED).
     *
     * @param string[] $prevDates
     * @param string[] $newDates
     * @return string|null Pesan error validasi bila kuota/kelayakan tidak mencukupi, atau null bila berhasil.
     */
    private function applyQuotaTransitionForRequest(
        CutiRequest $cutiRequest,
        bool $wasApproved,
        array $prevDates,
        bool $isNowApproved,
        array $newDates
    ): ?string {
        if (!$this->isQuotaCutiType($cutiRequest->request_type)) {
            return null;
        }

        $prevDeductedDays = $wasApproved ? (count($prevDates) ?: (int)$cutiRequest->total_days) : 0;
        $prevByYear = $wasApproved ? $this->groupDatesByYear($prevDates) : [];
        $newByYear = $isNowApproved ? $this->groupDatesByYear($newDates) : [];
        $fallbackYear = $cutiRequest->start_date
            ? (int)Carbon::parse($cutiRequest->start_date)->year
            : $this->currentWibYear();

        if ($wasApproved && empty($prevByYear) && $prevDeductedDays > 0) {
            $prevByYear[$fallbackYear] = array_fill(0, $prevDeductedDays, $cutiRequest->start_date?->format('Y-m-d') ?? "{$fallbackYear}-01-01");
        }
        if ($isNowApproved && empty($newByYear) && (int)$cutiRequest->total_days > 0) {
            $newByYear[$fallbackYear] = array_fill(0, (int)$cutiRequest->total_days, $cutiRequest->start_date?->format('Y-m-d') ?? "{$fallbackYear}-01-01");
        }

        $affectedYears = array_values(array_unique(array_merge(array_keys($prevByYear), array_keys($newByYear))));
        sort($affectedYears);

        $rules = $this->ruleService->getRules();
        $yearChanges = [];

        foreach ($affectedYears as $yr) {
            $pDates = $prevByYear[$yr] ?? [];
            $nDates = $newByYear[$yr] ?? [];
            $prevYDays = $wasApproved ? count($pDates) : 0;
            $newYDays = $isNowApproved ? count($nDates) : 0;
            $deltaDays = $newYDays - $prevYDays;
            $deltaCtd = ($cutiRequest->request_type === 'CTD') ? ($newYDays - $prevYDays) : 0;

            $pMonthMap = $wasApproved ? $this->buildMonthCountMap($pDates) : [];
            $nMonthMap = $isNowApproved ? $this->buildMonthCountMap($nDates) : [];
            $monthDiff = [];
            foreach (array_unique(array_merge(array_keys($pMonthMap), array_keys($nMonthMap))) as $mKey) {
                $diff = ($nMonthMap[$mKey] ?? 0) - ($pMonthMap[$mKey] ?? 0);
                if ($diff !== 0) {
                    $monthDiff[$mKey] = $diff;
                }
            }

            if ($deltaDays === 0 && $deltaCtd === 0 && empty($monthDiff)) {
                continue;
            }

            $kuota = $this->ensureKuotaForNaker($cutiRequest->nama, $cutiRequest->user, $cutiRequest->layanan, (int)$yr);
            if ($deltaDays > 0) {
                $eval = $this->ruleService->evaluateKuota($kuota, $rules);
                if (!$eval['eligible']) {
                    return "Tidak dapat menyetujui cuti karena {$kuota->nama} belum memenuhi syarat minimal masa kerja ({$eval['reason']}).";
                }
                if ($cutiRequest->request_type === 'CUTI_TAHUNAN' && $kuota->sisa_cuti < $deltaDays) {
                    return "Sisa kuota cuti tahun {$yr} tidak mencukupi. Sisa cuti {$kuota->nama} saat ini adalah {$kuota->sisa_cuti} hari (tambahan kebutuhan {$deltaDays} hari).";
                }
            }

            $yearChanges[] = [$kuota, $deltaDays, $deltaCtd, $monthDiff];
        }

        foreach ($yearChanges as [$kuotaObj, $dDays, $dCtd, $mDiff]) {
            $this->applyKuotaDelta($kuotaObj, $dDays, $dCtd, $mDiff);
        }

        return null;
    }

    /**
     * Validasi & Approval oleh Desk Control (DC) (Alur 2 & 3: Penetapan Jadwal Final / Switch).
     */
    public function approveRequest(Request $request, CutiRequest $cutiRequest): JsonResponse
    {
        $user = $request->user();
        if (!$this->isCutiManager($user)) {
            return response()->json(['message' => 'Hanya petugas Desk Control (DC), SPV, atau Admin yang berhak memvalidasi permohonan cuti.'], 403);
        }

        $request->validate([
            'action'           => ['required', 'string', 'in:APPROVE_SESUAI,APPROVE_SWITCH,REJECT'],
            'dates_approved'   => ['nullable', 'array'],
            'dates_approved.*' => ['date_format:Y-m-d'],
            'switch_notes'     => ['nullable', 'string', 'max:1000'],
        ]);

        $action = $request->input('action');

        $finalSync = null;
        DB::beginTransaction();
        try {
            $wasApproved = in_array($cutiRequest->status, ['APPROVED_SESUAI', 'APPROVED_SWITCH']);
            $prevDates = $wasApproved ? $this->extractRequestDates($cutiRequest, true) : [];
            $prevCompanyNotes = (string)($cutiRequest->company_notes ?? '');

            if ($action === 'APPROVE_SESUAI') {
                $cutiRequest->status = 'APPROVED_SESUAI';
                $approvedDates = !empty($cutiRequest->dates_requested)
                    ? (array)$cutiRequest->dates_requested
                    : $this->extractRequestDates($cutiRequest, false);
                $approvedDates = array_values(array_unique(array_filter(array_map('strval', $approvedDates))));
                sort($approvedDates);
                $cutiRequest->dates_approved = $approvedDates;
                if (!empty($approvedDates)) {
                    $cutiRequest->start_date = $approvedDates[0];
                    $cutiRequest->end_date = end($approvedDates);
                    $cutiRequest->total_days = count($approvedDates);
                }
                $cutiRequest->switch_notes = $request->input('switch_notes') ?: 'Disetujui sesuai permohonan awal oleh Desk Control.';
            } elseif ($action === 'APPROVE_SWITCH') {
                $cutiRequest->status = 'APPROVED_SWITCH';
                $approvedDates = $request->input('dates_approved');
                if (empty($approvedDates)) {
                    $approvedDates = $this->extractRequestDates($cutiRequest, false);
                } else {
                    $approvedDates = array_values(array_unique(array_filter(array_map('strval', $approvedDates))));
                    sort($approvedDates);
                }
                $cutiRequest->dates_approved = $approvedDates;
                if (!empty($approvedDates)) {
                    $cutiRequest->start_date = $approvedDates[0];
                    $cutiRequest->end_date = end($approvedDates);
                    $cutiRequest->total_days = count($approvedDates);
                }
                $cutiRequest->switch_notes = $request->input('switch_notes') ?: 'Jadwal cuti disesuaikan / digeser oleh Desk Control untuk pemenuhan kuota shift.';
            } else {
                $cutiRequest->status = 'REJECTED';
                $cutiRequest->dates_approved = null;
                $cutiRequest->company_approved = false;
                $cutiRequest->company_approved_at = null;
                $cutiRequest->company_approved_by = null;
                $cutiRequest->company_notes = null;
                $cutiRequest->switch_notes = $request->input('switch_notes') ?: 'Permohonan cuti tidak dapat disetujui oleh Desk Control.';
            }

            $cutiRequest->approved_by = $user->id;
            $cutiRequest->approved_at = now();
            $cutiRequest->save();

            $isNowApproved = in_array($action, ['APPROVE_SESUAI', 'APPROVE_SWITCH']);
            $newDates = $isNowApproved ? $this->extractRequestDates($cutiRequest, true) : [];

            $transitionError = $this->applyQuotaTransitionForRequest(
                $cutiRequest,
                $wasApproved,
                $prevDates,
                $isNowApproved,
                $newDates
            );
            if ($transitionError !== null) {
                DB::rollBack();
                return response()->json(['message' => $transitionError], 422);
            }

            if ($cutiRequest->request_type === 'CTD') {
                if (!$wasApproved && $isNowApproved) {
                    foreach ($newDates as $ctdDate) {
                        $finalSync = $this->finalScheduleImportService->applyShiftCodeOverrideForNaker(
                            (string)$cutiRequest->nama,
                            $cutiRequest->user_id,
                            (string)$ctdDate,
                            'CTD'
                        );
                    }
                    if (!empty($finalSync['updated'])) {
                        $cutiRequest->company_notes = '[FINAL_PREV_SHIFT:' . ($finalSync['previous_code'] ?? '') . ']';
                        $cutiRequest->save();
                    }
                } elseif ($wasApproved && !$isNowApproved) {
                    $prevFinalCode = null;
                    if (preg_match('/\[FINAL_PREV_SHIFT:([^\]]*)\]/', $prevCompanyNotes, $mPrev)) {
                        $prevFinalCode = trim((string)$mPrev[1]);
                    }
                    foreach ($prevDates as $ctdDate) {
                        $this->finalScheduleImportService->revertCtdOnFinalScheduleEntries(
                            (string)$cutiRequest->nama,
                            $cutiRequest->user_id,
                            (string)$ctdDate,
                            $prevFinalCode
                        );
                    }
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memproses validasi: ' . $e->getMessage()], 422);
        }

        if ($cutiRequest->request_type === 'CTD') {
            if ($isNowApproved) {
                $msg = !empty($finalSync['updated'])
                    ? "Pengajuan CTD {$cutiRequest->nama} berhasil disetujui. Kuota cuti terpotong {$cutiRequest->total_days} hari dan Jadwal Bulanan otomatis diubah menjadi CTD."
                    : "Pengajuan CTD {$cutiRequest->nama} berhasil disetujui. Kuota cuti terpotong {$cutiRequest->total_days} hari (akan otomatis tampil di Jadwal Bulanan saat Jadwal Final tersedia).";
            } else {
                $msg = "Pengajuan CTD {$cutiRequest->nama} telah ditolak oleh Desk Control (kuota cuti tidak dipotong).";
            }
        } else {
            $msg = match ($action) {
                'APPROVE_SESUAI' => "Permohonan cuti {$cutiRequest->nama} berhasil disetujui sesuai tanggal yang diajukan.",
                'APPROVE_SWITCH' => "Jadwal cuti {$cutiRequest->nama} berhasil ditetapkan dengan penyesuaian switch tanggal oleh Desk Control.",
                'REJECT'         => "Permohonan cuti {$cutiRequest->nama} telah ditolak dan kuota terkait disesuaikan kembali.",
            };
        }

        return response()->json([
            'message'                => $msg,
            'data'                   => $cutiRequest,
            'final_schedule_updated' => !empty($finalSync['updated']),
        ]);
    }

    /**
     * Pembatalan permohonan / jadwal cuti:
     * - Naker pemilik pengajuan boleh membatalkan pengajuan yang masih PENDING.
     * - Desk Control (DC / SPV / Admin) boleh membatalkan pengajuan PENDING maupun yang sudah di-ACC/CTD,
     *   dan jatah kuota cuti tahunan naker otomatis bertambah kembali sesuai jumlah hari yang dibatalkan.
     */
    public function cancelRequest(Request $request, CutiRequest $cutiRequest): JsonResponse
    {
        $user = $request->user();
        $isManager = $this->isCutiManager($user);
        $isOwner = ($cutiRequest->user_id && (int)$cutiRequest->user_id === (int)$user->id)
            || ($this->normalizeName($cutiRequest->nama) === $this->normalizeName($user->name));

        if (!$isManager && !$isOwner) {
            return response()->json([
                'message' => 'Anda tidak berhak membatalkan permohonan milik naker lain.'
            ], 403);
        }

        if (in_array($cutiRequest->status, ['CANCELLED', 'REJECTED'], true)) {
            return response()->json([
                'message' => 'Permohonan ini sudah dibatalkan atau ditolak sebelumnya.'
            ], 422);
        }

        if (!$isManager && $cutiRequest->status !== 'PENDING') {
            return response()->json([
                'message' => 'Permohonan yang sudah divalidasi Desk Control hanya dapat dibatalkan oleh Desk Control (DC).'
            ], 422);
        }

        $validated = $request->validate([
            'reason'       => ['nullable', 'string', 'max:500'],
            'switch_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $note = trim((string)($validated['reason'] ?? $validated['switch_notes'] ?? ''));

        DB::beginTransaction();
        try {
            $wasApproved = in_array($cutiRequest->status, ['APPROVED_SESUAI', 'APPROVED_SWITCH'], true);
            $prevDates = $wasApproved ? $this->extractRequestDates($cutiRequest, true) : [];
            $existingCompanyNotes = (string)($cutiRequest->company_notes ?? '');
            $prevFinalCode = null;
            if ($cutiRequest->request_type === 'CTD' && preg_match('/\[FINAL_PREV_SHIFT:([^\]]*)\]/', $existingCompanyNotes, $mPrev)) {
                $prevFinalCode = trim((string)$mPrev[1]);
            }

            $cutiRequest->status = 'CANCELLED';
            $cutiRequest->dates_approved = null;
            $cutiRequest->company_approved = false;
            $cutiRequest->company_approved_at = null;
            $cutiRequest->company_approved_by = null;
            $cutiRequest->company_notes = null;
            $cutiRequest->switch_notes = $note !== ''
                ? $note
                : ($isManager ? 'Dibatalkan oleh Desk Control.' : 'Dibatalkan oleh Naker sebelum validasi.');
            $cutiRequest->approved_by = $user->id;
            $cutiRequest->approved_at = now();
            $cutiRequest->save();

            $transitionError = $this->applyQuotaTransitionForRequest(
                $cutiRequest,
                $wasApproved,
                $prevDates,
                false,
                []
            );
            if ($transitionError !== null) {
                DB::rollBack();
                return response()->json(['message' => $transitionError], 422);
            }

            if ($cutiRequest->request_type === 'CTD' && $wasApproved) {
                foreach ($prevDates as $ctdDate) {
                    $this->finalScheduleImportService->revertCtdOnFinalScheduleEntries(
                        (string)$cutiRequest->nama,
                        $cutiRequest->user_id,
                        (string)$ctdDate,
                        $prevFinalCode
                    );
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal membatalkan permohonan: ' . $e->getMessage()], 422);
        }

        $msg = ($wasApproved && $this->isQuotaCutiType($cutiRequest->request_type))
            ? "Jadwal {$cutiRequest->nama} berhasil dibatalkan dan jatah kuota cuti telah dikembalikan."
            : "Permohonan {$cutiRequest->nama} berhasil dibatalkan.";

        return response()->json([
            'message' => $msg,
            'data'    => $cutiRequest,
        ]);
    }

    /**
     * Pengajuan / Pencatatan Cuti Mendadak (CTD) hari-H duty:
     * - Agent/TS mengajukan untuk akun sendiri (khusus tanggal di bulan berjalan WIB) -> status PENDING menunggu ACC DC.
     * - Saat di-ACC DC, kuota tahunan otomatis terpotong 1 hari dan Jadwal Bulanan berubah menjadi CTD.
     */
    public function storeCtd(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $isManager = $this->isCutiManager($currentUser);

        $request->validate([
            'nama'     => [$isManager ? 'required' : 'nullable', 'string', 'max:255'],
            'tanggal'  => ['required', 'date'],
            'alasan'   => ['required', 'string', 'max:500'],
            'layanan'  => ['nullable', 'string', 'max:255'],
            'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
        ]);

        $namaInput = trim((string)$request->input('nama', ''));
        $normCurrent = $this->normalizeName($currentUser->name);

        if (!$isManager && $namaInput !== '' && $this->normalizeName($namaInput) !== $normCurrent) {
            return response()->json([
                'message' => 'Hanya petugas Desk Control (DC) yang dapat mencatat CTD atas nama naker lain. Anda hanya dapat mengajukan CTD untuk akun sendiri.',
            ], 403);
        }

        if (!$isManager) {
            $namaInput = trim($currentUser->name);
        }

        $tanggalCarbon = Carbon::parse($request->input('tanggal'), 'Asia/Jakarta');
        $tanggal = $tanggalCarbon->format('Y-m-d');
        $alasan = trim((string)$request->input('alasan'));
        $targetYear = (int)$tanggalCarbon->year;

        // Untuk Agent/Naker: tanggal CTD khusus bulan berjalan WIB (karena insidental hari-H)
        if (!$isManager) {
            $nowWib = Carbon::now('Asia/Jakarta');
            $curStart = $nowWib->copy()->startOfMonth()->format('Y-m-d');
            $curEnd = $nowWib->copy()->endOfMonth()->format('Y-m-d');
            if ($tanggal < $curStart || $tanggal > $curEnd) {
                $monthNamesId = [
                    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
                ];
                $curMonthLabel = ($monthNamesId[(int)$nowWib->month] ?? '') . ' ' . $nowWib->year;
                return response()->json([
                    'message' => "Tanggal pengajuan CTD hanya berlaku untuk bulan berjalan ({$curMonthLabel}: {$curStart} s/d {$curEnd}).",
                ], 422);
            }
        }

        $storedCtdEvidencePath = null;
        DB::beginTransaction();
        try {
            $hintUser = $isManager ? null : $currentUser;
            $kuota = $this->ensureKuotaForNaker($namaInput, $hintUser, $request->input('layanan'), $targetYear);
            $matchedUserCtd = $hintUser ?: $this->ruleService->resolveMatchedUser($namaInput);
            $ctdResY = $matchedUserCtd?->resigned_year ?: $kuota->resigned_year;
            $ctdResM = $matchedUserCtd?->resigned_month ?: $kuota->resigned_month;
            if ($this->ruleService->isPeriodAfterResign($targetYear, (int)$tanggalCarbon->month, $ctdResY, $ctdResM)) {
                DB::rollBack();
                $effLabel = $this->ruleService->formatNextMonthLabel((int)$ctdResY, (int)$ctdResM);
                return response()->json([
                    'message' => "{$kuota->nama} berstatus Resign (tereliminasi mulai {$effLabel}) sehingga tidak dapat mengajukan/mencatat CTD.",
                ], 422);
            }
            $rules = $this->ruleService->getRules();
            $eval = $this->ruleService->evaluateKuota($kuota, $rules);
            if (!$eval['eligible']) {
                DB::rollBack();
                return response()->json([
                    'message' => "CTD tidak dapat diajukan karena {$kuota->nama} belum memenuhi syarat minimal masa kerja {$rules['min_tenure_months']} bulan ({$eval['reason']})."
                ], 422);
            }

            // Cegah pencatatan/pengajuan CTD ganda pada tanggal yang sama
            $normTarget = $this->normalizeName($kuota->nama);
            $existingCtd = CutiRequest::where('request_type', 'CTD')
                ->whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
                ->where(function ($q) use ($kuota, $normTarget) {
                    if ($kuota->user_id) {
                        $q->where('user_id', $kuota->user_id);
                        if ($normTarget !== '') {
                            $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normTarget]);
                        }
                    } elseif ($normTarget !== '') {
                        $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normTarget]);
                    }
                })
                ->whereDate('start_date', '<=', $tanggal)
                ->whereDate('end_date', '>=', $tanggal)
                ->get();
            foreach ($existingCtd as $ctdRow) {
                $rowDates = !empty($ctdRow->dates_approved)
                    ? $this->extractRequestDates($ctdRow, true)
                    : $this->extractRequestDates($ctdRow, false);
                if (in_array($tanggal, $rowDates, true)) {
                    DB::rollBack();
                    $dupNote = $ctdRow->status === 'PENDING'
                        ? "Pengajuan CTD untuk {$kuota->nama} pada tanggal {$tanggal} sudah ada dan sedang menunggu validasi DC."
                        : "CTD untuk {$kuota->nama} pada tanggal {$tanggal} sudah tercatat sebelumnya.";
                    return response()->json(['message' => $dupNote], 422);
                }
            }

            $latestLabul = $this->labulService->findLatestEntryBeforePeriod(
                $kuota->nama,
                $kuota->user_id,
                (int)$tanggalCarbon->year,
                (int)$tanggalCarbon->month
            );
            $effectiveKhd = round((float)($latestLabul?->kehadiran_pct ?? $kuota->kehadiran_pct ?? 100.0), 2);
            $effectiveKtp = round((float)($latestLabul?->ketepatan_hadir_pct ?? $kuota->ketepatan_hadir_pct ?? 100.0), 2);
            $effectiveLate = (int)($latestLabul?->total_late_minutes ?? $kuota->total_late_minutes ?? 0);

            $ctdEvMeta = null;
            if ($request->hasFile('evidence')) {
                $ctdEvMeta = $this->imageCompressionService->storeEvidence(
                    $request->file('evidence'),
                    "cuti-evidence/{$targetYear}/" . $tanggalCarbon->format('m')
                );
                $storedCtdEvidencePath = $ctdEvMeta['path'];
            }

            if (!$isManager) {
                $createdReq = CutiRequest::create([
                    'user_id'                     => $kuota->user_id ?: $currentUser->id,
                    'nama'                        => $kuota->nama,
                    'layanan'                     => $kuota->layanan,
                    'request_type'                => 'CTD',
                    'start_date'                  => $tanggal,
                    'end_date'                    => $tanggal,
                    'dates_requested'             => [$tanggal],
                    'dates_approved'              => null,
                    'total_days'                  => 1,
                    'alasan'                      => "[CTD - CUTI MENDADAK] " . $alasan,
                    'evidence_path'               => $ctdEvMeta['path'] ?? null,
                    'evidence_original_name'      => $ctdEvMeta['original_name'] ?? null,
                    'evidence_mime_type'          => $ctdEvMeta['mime_type'] ?? null,
                    'evidence_size'               => $ctdEvMeta['size'] ?? null,
                    'evidence_original_size'      => $ctdEvMeta['original_size'] ?? null,
                    'evidence_compression_engine' => $ctdEvMeta['engine'] ?? null,
                    'kehadiran_pct'               => $effectiveKhd,
                    'ketepatan_hadir_pct'         => $effectiveKtp,
                    'late_minutes'                => $effectiveLate,
                    'status'                      => 'PENDING',
                    'switch_notes'                => null,
                    'company_notes'               => null,
                    'approved_by'                 => null,
                    'approved_at'                 => null,
                ]);

                DB::commit();

                return response()->json([
                    'message'                => "Pengajuan CTD untuk {$kuota->nama} tanggal {$tanggal} berhasil dikirim dan menunggu validasi & approval Desk Control (DC). Kuota & Jadwal Bulanan akan otomatis diperbarui setelah di-ACC DC.",
                    'data'                   => $createdReq,
                    'pending_approval'       => true,
                    'final_schedule_updated' => false,
                ], 201);
            }

            $monthDiff = $this->buildMonthCountMap([$tanggal]);
            $this->applyKuotaDelta($kuota, 1, 1, $monthDiff);

            // Terapkan CTD langsung ke Jadwal Bulanan (Jadwal Final) yang sudah diunggah DC
            $finalSync = $this->finalScheduleImportService->applyShiftCodeOverrideForNaker(
                $kuota->nama,
                $kuota->user_id,
                $tanggal,
                'CTD'
            );

            // Catat audit CTD ke cuti_requests (insidental hari-H, bukan untuk Jadwal Matriks & Request)
            $createdReq = CutiRequest::create([
                'user_id'                     => $kuota->user_id ?: $currentUser->id,
                'nama'                        => $kuota->nama,
                'layanan'                     => $kuota->layanan,
                'request_type'                => 'CTD',
                'start_date'                  => $tanggal,
                'end_date'                    => $tanggal,
                'dates_requested'             => [$tanggal],
                'dates_approved'              => [$tanggal],
                'total_days'                  => 1,
                'alasan'                      => "[CTD - CUTI MENDADAK] " . $alasan,
                'evidence_path'               => $ctdEvMeta['path'] ?? null,
                'evidence_original_name'      => $ctdEvMeta['original_name'] ?? null,
                'evidence_mime_type'          => $ctdEvMeta['mime_type'] ?? null,
                'evidence_size'               => $ctdEvMeta['size'] ?? null,
                'evidence_original_size'      => $ctdEvMeta['original_size'] ?? null,
                'evidence_compression_engine' => $ctdEvMeta['engine'] ?? null,
                'kehadiran_pct'               => $effectiveKhd,
                'ketepatan_hadir_pct'         => $effectiveKtp,
                'late_minutes'                => $effectiveLate,
                'status'                      => 'APPROVED_SESUAI',
                'switch_notes'                => 'CTD insidental hari-H: memotong kuota tahunan & memperbarui Jadwal Bulanan.',
                'company_notes'               => !empty($finalSync['updated'])
                    ? '[FINAL_PREV_SHIFT:' . ($finalSync['previous_code'] ?? '') . ']'
                    : null,
                'approved_by'                 => $currentUser->id,
                'approved_at'                 => now(),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($storedCtdEvidencePath) {
                Storage::disk('public')->delete($storedCtdEvidencePath);
            }
            return response()->json(['message' => 'Gagal mencatat CTD: ' . $e->getMessage()], 422);
        }

        $msg = !empty($finalSync['updated'])
            ? "CTD untuk {$kuota->nama} pada tanggal {$tanggal} berhasil dicatat dan otomatis mengubah Jadwal Bulanan menjadi CTD (Sisa cuti sekarang: {$kuota->sisa_cuti} hari)."
            : "CTD untuk {$kuota->nama} pada tanggal {$tanggal} berhasil dicatat. Sisa cuti tahunan terpotong 1 hari (Sisa sekarang: {$kuota->sisa_cuti} hari) dan akan otomatis tampil di Jadwal Bulanan saat Jadwal Final periode terkait tersedia.";

        return response()->json([
            'message'                => $msg,
            'data'                   => $kuota,
            'request'                => $createdReq,
            'final_schedule_updated' => !empty($finalSync['updated']),
            'previous_shift'         => $finalSync['previous_code'] ?? null,
            'final_schedule_title'   => $finalSync['schedule_title'] ?? null,
        ], 201);
    }

    /**
     * Helper membangun payload awal baris naker pada Schedule Matrix tanpa duplikasi logika.
     */
    private function initMatrixNakerRow(
        string $nama,
        ?CutiKuota $kuota,
        ?User $user,
        int $daysInMonth,
        int $fallbackId,
        ?string $layananOverride = null
    ): array {
        $sip = $this->ruleService->resolveUsernameSip($user, $nama);
        $finger = $this->ruleService->resolveFingerId($kuota, $user);
        $layanan = $this->ruleService->resolveUserLayanan($user, $layananOverride ?: $kuota?->layanan);
        $level = $this->ruleService->resolveLevel($layanan);
        $teamLeader = $this->ruleService->resolveTeamLeader($kuota, $user);

        $rules = $this->ruleService->getRules();
        $eval = $kuota
            ? $this->ruleService->evaluateKuota($kuota, $rules)
            : $this->ruleService->evaluateEligibility($user?->join_date, $rules);
        $hakCuti = (int)$eval['hak_cuti'];
        $diambil = $kuota ? max(0, (int)$kuota->cuti_diambil) : 0;

        return [
            'id'           => $user?->id ?: ($kuota?->id ?? $fallbackId),
            'kuota_id'     => $kuota?->id,
            'user_id'      => $user?->id ?: $kuota?->user_id,
            'nama'         => $nama,
            'username_sip' => $sip,
            'finger_id'    => $finger,
            'gender'       => $this->ruleService->resolveGender($kuota, $user) ?? '',
            'level'        => $level,
            'layanan'      => $layanan,
            'team_leader'  => $teamLeader,
            'hak_cuti'     => $hakCuti,
            'sisa_cuti'    => max(0, $hakCuti - $diambil),
            'eligible_cuti'=> $eval['eligible'],
            'join_date'    => $eval['join_date'],
            'days'         => array_fill(1, $daysInMonth, null),
            'total_l'      => 0,
            'total_cuti'   => 0,
            'total_ctd'    => 0,
            'total_ctsk'   => 0,
            'total_off'    => 0,
            'requests'     => [],
        ];
    }

    /**
     * Jadwal & Matriks Harian Request Cuti & Request OFF (seperti OUTPUT REQ CUTI & OFF.xlsx).
     */
    public function scheduleMatrix(Request $request): JsonResponse
    {
        $caller = $request->user();
        $isManager = $caller ? $this->isCutiManager($caller) : false;
        $normCaller = $caller ? $this->normalizeName($caller->name) : '';

        $nowWib = Carbon::now('Asia/Jakarta');
        $month = (int)$request->input('month', $nowWib->month);
        if ($month < 1 || $month > 12) $month = (int)$nowWib->month;
        $year = (int)$request->input('year', $nowWib->year);
        if ($year < 2020 || $year > 2050) $year = (int)$nowWib->year;

        $this->syncOperationalUsersKuota($year);

        $statusFilter = strtoupper(trim((string)$request->input('status', '')));
        $layananFilter = $request->input('layanan');
        $searchFilter = trim((string)$request->input('search', ''));
        $onlyRequested = filter_var($request->input('only_requested', true), FILTER_VALIDATE_BOOLEAN);

        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $dtEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $daysInMonth = $dtStart->daysInMonth;

        $monthNamesId = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        $monthName = $monthNamesId[$month] . ' ' . $year;

        // Build array of dates in month
        $dates = [];
        $dayNamesMap = [
            'Sunday' => 'Min', 'Monday' => 'Sen', 'Tuesday' => 'Sel',
            'Wednesday' => 'Rab', 'Thursday' => 'Kam', 'Friday' => 'Jum', 'Saturday' => 'Sab'
        ];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $cur = Carbon::createFromDate($year, $month, $d);
            $dayNameEn = $cur->format('l');
            $dates[] = [
                'day'         => $d,
                'date'        => $cur->format('Y-m-d'),
                'day_name'    => $dayNamesMap[$dayNameEn] ?? substr($dayNameEn, 0, 3),
                'day_name_en' => $dayNameEn,
                'is_weekend'  => in_array($dayNameEn, ['Saturday', 'Sunday']),
            ];
        }

        // Query CutiRequest overlapping with this month (exclude CTD insidental karena output CTD masuk ke Jadwal Bulanan)
        $reqQuery = CutiRequest::query()
            ->where('request_type', '!=', 'CTD')
            ->where(function ($q) use ($dtStart, $dtEnd) {
                $q->whereBetween('start_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhere(function ($sub) use ($dtStart, $dtEnd) {
                      $sub->where('start_date', '<=', $dtStart->format('Y-m-d'))
                          ->where('end_date', '>=', $dtEnd->format('Y-m-d'));
                  });
            });

        if ($statusFilter === 'PENDING') {
            $reqQuery->where('status', 'PENDING');
        } elseif ($statusFilter === 'FORECAST' || $statusFilter === 'APPROVED') {
            $reqQuery->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH']);
        } elseif ($statusFilter === 'ACTUAL') {
            $reqQuery->where(function ($q) {
                $q->where('company_approved', true)
                  ->orWhere('status', 'APPROVED_COMPANY');
            });
        } elseif ($statusFilter === 'REJECTED') {
            $reqQuery->where('status', 'REJECTED');
        } elseif ($statusFilter === 'CANCELLED') {
            $reqQuery->where('status', 'CANCELLED');
        } else {
            $reqQuery->whereNotIn('status', ['REJECTED', 'CANCELLED']);
        }

        if (!empty($layananFilter)) {
            $reqQuery->where('layanan', $layananFilter);
        }

        if (!empty($searchFilter)) {
            $reqQuery->where(function ($b) use ($searchFilter) {
                $b->where('nama', 'LIKE', "%{$searchFilter}%")
                  ->orWhere('layanan', 'LIKE', "%{$searchFilter}%");
            });
        }

        $requests = $reqQuery->get();

        // Get Users for SIP account and gender
        $users = User::with('roles')->get();
        $userMap = [];
        foreach ($users as $u) {
            $norm = $this->normalizeName($u->name);
            $userMap[$norm] = $u;
        }

        // Get all Kuotas aktif (keluarkan naker yang sudah resign/tereliminasi serta akun dummy tanpa layanan)
        $allKuotasRaw = CutiKuota::with('user')->where('tahun', $year)->get()
            ->filter(fn($k) => $this->ruleService->isOperationalKuota($k, $userMap[$this->normalizeName($k->nama)] ?? $k->user))
            ->values();
        $allKuotas = $allKuotasRaw->filter(function ($k) use ($year, $month, $userMap) {
            $norm = $this->normalizeName($k->nama);
            $u = $userMap[$norm] ?? null;
            $resY = $u?->resigned_year ?: $k->resigned_year;
            $resM = $u?->resigned_month ?: $k->resigned_month;
            return !$this->ruleService->isPeriodAfterResign($year, $month, $resY, $resM);
        })->values();

        $kuotaMap = [];
        $availableLayanans = $allKuotas->pluck('layanan')->filter(fn($l) => !empty($l) && !str_starts_with(trim($l), '='))->unique()->sort()->values();

        foreach ($allKuotasRaw as $k) {
            $norm = $this->normalizeName($k->nama);
            $kuotaMap[$norm] = $k;
        }

        // Build Nakers Matrix Map
        $nakersMap = [];

        foreach ($requests as $req) {
            $norm = $this->normalizeName($req->nama);
            $canSeePrivateNotes = $isManager || ($normCaller !== '' && $norm === $normCaller);

            if (!isset($nakersMap[$norm])) {
                $kuota = $kuotaMap[$norm] ?? null;
                $user = $userMap[$norm] ?? null;
                $nakersMap[$norm] = $this->initMatrixNakerRow(
                    $req->nama,
                    $kuota,
                    $user,
                    $daysInMonth,
                    count($nakersMap) + 1,
                    $req->layanan
                );
            }

            $alasanText = $canSeePrivateNotes ? $req->alasan : null;
            $switchNotesText = $canSeePrivateNotes ? $req->switch_notes : null;
            $companyNotesText = $canSeePrivateNotes ? $req->company_notes : null;

            $nakersMap[$norm]['requests'][] = [
                'id'               => $req->id,
                'nama'             => $req->nama,
                'layanan'          => $req->layanan,
                'request_type'     => $req->request_type,
                'start_date'       => $req->start_date?->format('Y-m-d'),
                'end_date'         => $req->end_date?->format('Y-m-d'),
                'dates_requested'  => $req->dates_requested,
                'dates_approved'   => $req->dates_approved,
                'status'           => $req->status,
                'company_approved' => (bool)$req->company_approved,
                'total_days'       => $req->total_days,
                'alasan'           => $alasanText,
                'switch_notes'     => $switchNotesText,
                'company_notes'    => $companyNotesText,
            ];

            $datesToMark = [];
            if ($statusFilter === 'PENDING') {
                $datesToMark = !empty($req->dates_requested) ? (array)$req->dates_requested : [];
            } elseif ($req->status === 'APPROVED_SWITCH' && !empty($req->dates_approved)) {
                $datesToMark = (array)$req->dates_approved;
            } elseif (!empty($req->dates_approved)) {
                $datesToMark = (array)$req->dates_approved;
            } elseif (!empty($req->dates_requested)) {
                $datesToMark = (array)$req->dates_requested;
            }

            if (empty($datesToMark)) {
                $datesToMark = $this->extractRequestDates($req, false);
            }

            $tag = $this->mapMatrixTag($req->request_type);

            foreach ($datesToMark as $dStr) {
                if (empty($dStr)) continue;
                $dTime = strtotime($dStr);
                $dMonth = (int)date('n', $dTime);
                $dYear = (int)date('Y', $dTime);
                $dDay = (int)date('j', $dTime);

                if ($dMonth === $month && $dYear === $year && $dDay >= 1 && $dDay <= $daysInMonth) {
                    $nakersMap[$norm]['days'][$dDay] = [
                        'type'             => $tag,
                        'request_type'     => $req->request_type,
                        'status'           => $req->status,
                        'company_approved' => (bool)$req->company_approved,
                        'request_id'       => $req->id,
                        'alasan'           => $alasanText,
                        'switch_notes'     => $switchNotesText,
                        'company_notes'    => $companyNotesText,
                        'is_switched'      => ($req->status === 'APPROVED_SWITCH'),
                        'date'             => $dStr,
                    ];
                }
            }
        }

        // 1. Bila user melakukan pencarian (searchFilter), muat seluruh naker yang cocok meskipun belum ada pengajuan
        if (!empty($searchFilter)) {
            $sLower = strtolower(trim($searchFilter));

            $matchesSearchTerm = function ($lk) use ($sLower, $userMap) {
                $norm = $this->normalizeName($lk->nama);
                $user = $userMap[$norm] ?? null;
                $sipLower = strtolower((string)($user?->account ?? ''));
                $emailLower = strtolower((string)($user?->email ?? ''));
                $layLower = strtolower((string)$lk->layanan);

                return str_contains($norm, $sLower)
                    || str_contains($layLower, $sLower)
                    || (!empty($sipLower) && str_contains($sipLower, $sLower))
                    || (!empty($emailLower) && str_contains($emailLower, $sLower));
            };

            $matchingKuotas = $allKuotas->filter(function ($lk) use ($layananFilter, $matchesSearchTerm) {
                if (!empty($layananFilter) && $lk->layanan !== $layananFilter) {
                    return false;
                }
                return $matchesSearchTerm($lk);
            });

            if ($matchingKuotas->isEmpty() && !empty($layananFilter)) {
                $matchingKuotas = $allKuotas->filter($matchesSearchTerm);
            }

            foreach ($matchingKuotas as $lk) {
                $norm = $this->normalizeName($lk->nama);
                if (!isset($nakersMap[$norm])) {
                    $user = $userMap[$norm] ?? null;
                    $nakersMap[$norm] = $this->initMatrixNakerRow($lk->nama, $lk, $user, $daysInMonth, 1000);
                }
            }

            foreach ($users as $u) {
                if (!$this->ruleService->isOperationalNakerUser($u)) continue;
                $norm = $this->normalizeName($u->name);
                if (isset($nakersMap[$norm])) continue;
                if ($this->ruleService->isPeriodAfterResign($year, $month, $u->resigned_year, $u->resigned_month)) continue;

                $uNameLower = strtolower((string)$u->name);
                $uAccLower = strtolower((string)$u->account);
                $uEmailLower = strtolower((string)$u->email);
                $uJabatanLower = strtolower((string)$u->jabatan);

                if (str_contains($uNameLower, $sLower) || str_contains($uAccLower, $sLower) || str_contains($uEmailLower, $sLower) || str_contains($uJabatanLower, $sLower)) {
                    $kuota = $kuotaMap[$norm] ?? null;
                    $nakersMap[$norm] = $this->initMatrixNakerRow($u->name, $kuota, $u, $daysInMonth, 1000 + $u->id);
                }
            }
        } elseif (!empty($layananFilter)) {
            $layananKuotas = $allKuotas->where('layanan', $layananFilter);
            foreach ($layananKuotas as $lk) {
                $norm = $this->normalizeName($lk->nama);
                if (!isset($nakersMap[$norm])) {
                    $user = $userMap[$norm] ?? null;
                    $nakersMap[$norm] = $this->initMatrixNakerRow($lk->nama, $lk, $user, $daysInMonth, 1000);
                }
            }
        } elseif (!$onlyRequested) {
            foreach ($allKuotas as $lk) {
                $norm = $this->normalizeName($lk->nama);
                if (!isset($nakersMap[$norm])) {
                    $user = $userMap[$norm] ?? null;
                    $nakersMap[$norm] = $this->initMatrixNakerRow($lk->nama, $lk, $user, $daysInMonth, 1000);
                }
            }
        }

        // Compute row totals and daily summary
        $dailySummary = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dailySummary[$d] = [
                'day'        => $d,
                'total_l'    => 0,
                'total_cuti' => 0,
                'total_ctd'  => 0,
                'total_ctsk' => 0,
                'total_all'  => 0,
                'on_duty'    => 0,
            ];
        }

        $totalLAllNaker = 0;
        $totalCutiAllNaker = 0;
        $totalCtdAllNaker = 0;
        $totalCtskAllNaker = 0;

        foreach ($nakersMap as &$naker) {
            $rowL = 0;
            $rowCuti = 0;
            $rowCtd = 0;
            $rowCtsk = 0;
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $cell = $naker['days'][$d];
                if ($cell) {
                    if ($cell['type'] === 'L') {
                        $rowL++;
                        $dailySummary[$d]['total_l']++;
                        $totalLAllNaker++;
                    } elseif ($cell['type'] === 'CTD' || ($cell['request_type'] ?? '') === 'CTD') {
                        $rowCtd++;
                        $dailySummary[$d]['total_ctd']++;
                        $totalCtdAllNaker++;
                    } elseif ($cell['type'] === 'CTSK' || $this->isCtskType($cell['request_type'] ?? null)) {
                        $rowCtsk++;
                        $dailySummary[$d]['total_ctsk']++;
                        $totalCtskAllNaker++;
                    } else {
                        $rowCuti++;
                        $dailySummary[$d]['total_cuti']++;
                        $totalCutiAllNaker++;
                    }
                    $dailySummary[$d]['total_all']++;
                }
            }
            $naker['total_l'] = $rowL;
            $naker['total_cuti'] = $rowCuti;
            $naker['total_ctd'] = $rowCtd;
            $naker['total_ctsk'] = $rowCtsk;
            $naker['total_off'] = $rowL + $rowCuti + $rowCtd + $rowCtsk;
            $naker['total_hari_kerja'] = max(0, $daysInMonth - $rowL);
        }
        unset($naker);

        $nakerCountInMatrix = count($nakersMap);
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dailySummary[$d]['on_duty'] = max(0, $nakerCountInMatrix - $dailySummary[$d]['total_all']);
        }

        $nakersList = array_values($nakersMap);
        usort($nakersList, fn($a, $b) => strcmp($a['nama'], $b['nama']));

        foreach ($nakersList as $idx => &$nk) {
            $nk['no'] = $idx + 1;
        }
        unset($nk);

        // Compute summary counts yang terfilter secara dinamis mengikuti layanan dan periode
        $summaryReqQuery = CutiRequest::query()
            ->where(function ($q) use ($dtStart, $dtEnd) {
                $q->whereBetween('start_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhere(function ($sub) use ($dtStart, $dtEnd) {
                      $sub->where('start_date', '<=', $dtStart->format('Y-m-d'))
                          ->where('end_date', '>=', $dtEnd->format('Y-m-d'));
                  });
            });

        if (!empty($layananFilter)) {
            $summaryReqQuery->where('layanan', $layananFilter);
        }

        if (!empty($searchFilter)) {
            $summaryReqQuery->where(function ($b) use ($searchFilter) {
                $b->where('nama', 'LIKE', "%{$searchFilter}%")
                  ->orWhere('layanan', 'LIKE', "%{$searchFilter}%");
            });
        }

        $allMonthRequests = $summaryReqQuery->get();

        $countPending = $allMonthRequests->where('status', 'PENDING')->count();
        $countForecast = $allMonthRequests->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])->where('company_approved', false)->count();
        $countActual = $allMonthRequests->where('company_approved', true)->count();
        $countApproved = $allMonthRequests->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])->count();
        $countRejected = $allMonthRequests->where('status', 'REJECTED')->count();
        $countAll = $allMonthRequests->count();

        $nakersWithRequests = count(array_filter($nakersList, fn($nk) => ($nk['total_off'] ?? 0) > 0));
        $totalNakersInLayanan = count($nakersList);

        return response()->json([
            'month'          => $month,
            'year'           => $year,
            'month_name'     => $monthName,
            'days_in_month'  => $daysInMonth,
            'status_filter'  => $statusFilter,
            'dates'          => $dates,
            'nakers'         => $nakersList,
            'daily_summary'  => $dailySummary,
            'summary'        => [
                'total_naker_requesting' => $nakersWithRequests,
                'total_nakers_in_layanan'=> $totalNakersInLayanan,
                'total_pending'          => $countPending,
                'total_forecast'         => $countForecast,
                'total_actual'           => $countActual,
                'total_approved'         => $countApproved,
                'total_rejected'         => $countRejected,
                'total_all'              => $countAll,
                'total_days_l'           => $totalLAllNaker,
                'total_days_cuti'        => $totalCutiAllNaker,
                'total_days_ctd'         => $totalCtdAllNaker,
                'total_days_ctsk'        => $totalCtskAllNaker,
                'total_days_off'         => $totalLAllNaker + $totalCutiAllNaker + $totalCtdAllNaker + $totalCtskAllNaker,
            ],
            'layanans'       => $availableLayanans,
            'team_leaders'   => $isManager ? $this->getTeamLeaderOptions($year) : [],
        ]);
    }

    /**
     * Hapus sekumpulan tanggal dari CutiRequest yang overlap & kembalikan delta pemotongan kuota yang terlepas (per tahun & total).
     *
     * @return array{removed_days: int, removed_ctd: int, removed_months: array<string, int>, by_year: array<int, array{days: int, ctd: int, months: array<string, int>}>}
     */
    private function removeDatesFromOverlappingRequests(string $nama, string $canonicalNama, array $dates): array
    {
        $removedDays = 0;
        $removedCtd = 0;
        $removedMonths = [];
        $byYear = [];
        $normA = $this->normalizeName($nama);
        $normB = $this->normalizeName($canonicalNama);

        foreach (array_values(array_unique($dates)) as $d) {
            $overlaps = CutiRequest::whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
                ->where(function ($q) use ($normA, $normB) {
                    $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normA]);
                    if ($normB !== '' && $normB !== $normA) {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normB]);
                    }
                })
                ->where(function ($q) use ($d) {
                    $q->whereJsonContains('dates_requested', $d)
                      ->orWhereJsonContains('dates_approved', $d)
                      ->orWhere(function ($sub) use ($d) {
                          $sub->where('start_date', '<=', $d)->where('end_date', '>=', $d);
                      });
                })
                ->get();

            foreach ($overlaps as $reqRecord) {
                $wasApproved = in_array($reqRecord->status, ['APPROVED_SESUAI', 'APPROVED_SWITCH']);
                $isCutiType = $this->isQuotaCutiType($reqRecord->request_type);

                $oldReqDates = !empty($reqRecord->dates_requested)
                    ? array_map('strval', (array)$reqRecord->dates_requested)
                    : $this->extractRequestDates($reqRecord, false);
                $oldAppDates = !empty($reqRecord->dates_approved)
                    ? array_map('strval', (array)$reqRecord->dates_approved)
                    : [];

                if (!in_array($d, $oldReqDates, true) && !in_array($d, $oldAppDates, true)) {
                    continue;
                }

                if ($wasApproved && $isCutiType) {
                    $effectiveBefore = !empty($oldAppDates) ? $oldAppDates : $oldReqDates;
                    if (in_array($d, $effectiveBefore, true)) {
                        $dYear = (int)date('Y', strtotime($d));
                        $removedDays++;
                        $byYear[$dYear]['days'] = ($byYear[$dYear]['days'] ?? 0) + 1;
                        $byYear[$dYear]['ctd'] = $byYear[$dYear]['ctd'] ?? 0;
                        $byYear[$dYear]['months'] = $byYear[$dYear]['months'] ?? [];
                        if ($reqRecord->request_type === 'CTD') {
                            $removedCtd++;
                            $byYear[$dYear]['ctd']++;
                        }
                        foreach ($this->buildMonthCountMap([$d]) as $mName => $cnt) {
                            $removedMonths[$mName] = ($removedMonths[$mName] ?? 0) + $cnt;
                            $byYear[$dYear]['months'][$mName] = ($byYear[$dYear]['months'][$mName] ?? 0) + $cnt;
                        }
                    }
                }

                $reqDates = array_values(array_diff($oldReqDates, [$d]));
                $appDates = array_values(array_diff($oldAppDates, [$d]));

                if (empty($reqDates) && empty($appDates)) {
                    $reqRecord->delete();
                } else {
                    $reqRecord->dates_requested = $reqDates;
                    $reqRecord->dates_approved = !empty($appDates) ? $appDates : ($wasApproved ? [] : null);
                    $allRemaining = array_values(array_unique(array_merge($reqDates, $appDates)));
                    sort($allRemaining);
                    $reqRecord->start_date = $allRemaining[0];
                    $reqRecord->end_date = end($allRemaining);
                    $reqRecord->total_days = count($allRemaining);
                    $reqRecord->save();
                }
            }
        }

        return [
            'removed_days'   => $removedDays,
            'removed_ctd'    => $removedCtd,
            'removed_months' => $removedMonths,
            'by_year'        => $byYear,
        ];
    }

    /**
     * Edit / Custom Jadwal Per Kolom (Sel Matriks)
     */
    public function updateScheduleCell(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        if (!$this->isCutiManager($currentUser)) {
            return response()->json(['message' => 'Hanya petugas Desk Control (DC), SPV, atau Admin yang berhak mengelola jadwal matriks cuti.'], 403);
        }

        $validated = $request->validate([
            'nama'              => ['required', 'string', 'max:255'],
            'date'              => ['required', 'date_format:Y-m-d'],
            'end_date'          => ['nullable', 'date_format:Y-m-d'],
            'original_date'     => ['nullable', 'date_format:Y-m-d'],
            'original_end_date' => ['nullable', 'date_format:Y-m-d'],
            'action'            => ['required', 'in:SET,CLEAR'],
            'request_type'      => ['nullable', 'in:' . implode(',', self::ALL_REQUEST_TYPES)],
            'schedule_status'   => ['nullable', 'in:PENDING,FORECAST,ACTUAL'],
            'notes'             => ['nullable', 'string', 'max:500'],
            'layanan'           => ['nullable', 'string', 'max:255'],
            'existing_req_id'   => ['nullable', 'integer'],
            'is_shifted'        => ['nullable', 'boolean'],
        ]);

        $nama = trim($validated['nama']);
        $startDate = $validated['date'];
        $endDate = $validated['end_date'] ?? $startDate;
        if ($endDate < $startDate) {
            $endDate = $startDate;
        }

        $action = $validated['action'];
        $reqType = $validated['request_type'] ?? 'REQ_OFF';
        $schedStatus = $validated['schedule_status'] ?? 'FORECAST';
        $notes = $validated['notes'] ?? null;

        // Bangun daftar seluruh tanggal dalam rentang baru
        $s = Carbon::parse($startDate);
        $e = Carbon::parse($endDate);
        $allDates = [];
        for ($curr = $s->copy(); $curr->lte($e); $curr->addDay()) {
            $allDates[] = $curr->format('Y-m-d');
        }

        $origStart = $validated['original_date'] ?? null;
        $origEnd = $validated['original_end_date'] ?? $origStart;
        $isShifted = false;
        if (!empty($origStart)) {
            if ($origStart !== $startDate || (!empty($origEnd) && $origEnd !== $endDate)) {
                $isShifted = true;
            }
        }

        DB::beginTransaction();
        try {
            $primaryYear = (int)Carbon::parse($allDates[0])->year;
            $user = $this->ruleService->resolveMatchedUser($nama);
            $kuota = $this->ensureKuotaForNaker($nama, $user, $validated['layanan'] ?? null, $primaryYear);
            $canonicalNama = $kuota->nama;
            $layanan = $validated['layanan'] ?? $kuota->layanan;

            if ($action === 'CLEAR') {
                $datesToClear = $allDates;
                if ($isShifted && !empty($origStart)) {
                    $os = Carbon::parse($origStart);
                    $oe = Carbon::parse($origEnd ?: $origStart);
                    if ($oe < $os) $oe = $os->copy();
                    for ($curr = $os->copy(); $curr->lte($oe); $curr->addDay()) {
                        $datesToClear[] = $curr->format('Y-m-d');
                    }
                    $datesToClear = array_values(array_unique($datesToClear));
                }

                $removed = $this->removeDatesFromOverlappingRequests($nama, $canonicalNama, $datesToClear);
                foreach ($removed['by_year'] as $yr => $yrData) {
                    $kuotaYr = ((int)$yr === $primaryYear)
                        ? $kuota
                        : $this->ensureKuotaForNaker($canonicalNama, $user, $layanan, (int)$yr);
                    $monthDiff = [];
                    foreach ($yrData['months'] as $mName => $cnt) {
                        $monthDiff[$mName] = -$cnt;
                    }
                    if ($yrData['days'] > 0 || $yrData['ctd'] > 0 || !empty($monthDiff)) {
                        $this->applyKuotaDelta($kuotaYr, -$yrData['days'], -$yrData['ctd'], $monthDiff);
                    }
                }

                DB::commit();

                $rangeStr = count($allDates) > 1 ? "{$startDate} s/d {$endDate} (" . count($allDates) . " hari)" : $startDate;
                return response()->json([
                    'success' => true,
                    'message' => "Jadwal {$nama} pada tanggal {$rangeStr} berhasil dikosongkan.",
                ]);
            }

            // Action === 'SET'
            $rules = $this->ruleService->getRules();
            $eval = $this->ruleService->evaluateKuota($kuota, $rules);
            if ($this->isQuotaCutiType($reqType) && !$eval['eligible']) {
                DB::rollBack();
                return response()->json([
                    'message' => "Naker {$kuota->nama} belum memenuhi syarat minimal masa kerja {$rules['min_tenure_months']} bulan untuk mengambil {$reqType} ({$eval['reason']})."
                ], 422);
            }

            if ($reqType === 'REQ_OFF' && !$eval['eligible'] && !$rules['allow_req_off_below_tenure']) {
                DB::rollBack();
                return response()->json([
                    'message' => "Naker {$kuota->nama} belum memenuhi syarat minimal masa kerja untuk Request OFF ({$eval['reason']})."
                ], 422);
            }

            $removedByYear = [];
            $mergeYearRemoved = function (array $sourceByYear) use (&$removedByYear): void {
                foreach ($sourceByYear as $yr => $yrData) {
                    if (!isset($removedByYear[$yr])) {
                        $removedByYear[$yr] = ['days' => 0, 'ctd' => 0, 'months' => []];
                    }
                    $removedByYear[$yr]['days'] += $yrData['days'];
                    $removedByYear[$yr]['ctd'] += $yrData['ctd'];
                    foreach ($yrData['months'] as $mName => $cnt) {
                        $removedByYear[$yr]['months'][$mName] = ($removedByYear[$yr]['months'][$mName] ?? 0) + $cnt;
                    }
                }
            };

            // 1. JIKA GESER TANGGAL (SHIFT): Hapus state tanggal awal dari jadwal lama secara otomatis
            if ($isShifted && !empty($origStart)) {
                $os = Carbon::parse($origStart);
                $oe = Carbon::parse($origEnd ?: $origStart);
                if ($oe < $os) $oe = $os->copy();

                $origDates = [];
                for ($curr = $os->copy(); $curr->lte($oe); $curr->addDay()) {
                    $origDates[] = $curr->format('Y-m-d');
                }

                $datesToRemove = array_values(array_diff($origDates, $allDates));
                if (!empty($datesToRemove)) {
                    $resShift = $this->removeDatesFromOverlappingRequests($nama, $canonicalNama, $datesToRemove);
                    $mergeYearRemoved($resShift['by_year']);
                }
            }

            // Status konfigurasi untuk tanggal baru
            $companyApproved = false;
            $companyApprovedAt = null;
            $companyApprovedBy = null;
            $approvedBy = $currentUser?->id;
            $approvedAt = now();
            $datesApproved = $allDates;

            if ($schedStatus === 'PENDING') {
                $dbStatus = 'PENDING';
                $approvedBy = null;
                $approvedAt = null;
                $datesApproved = null;
            } elseif ($schedStatus === 'ACTUAL') {
                $dbStatus = 'APPROVED_SESUAI';
                $companyApproved = true;
                $companyApprovedAt = now();
                $companyApprovedBy = $currentUser?->id;
            } else { // FORECAST
                $dbStatus = $isShifted ? 'APPROVED_SWITCH' : 'APPROVED_SESUAI';
            }

            if ($isShifted && empty($notes)) {
                $origRangeStr = ($origStart === $origEnd) ? $origStart : "{$origStart} s/d {$origEnd}";
                $newRangeStr = ($startDate === $endDate) ? $startDate : "{$startDate} s/d {$endDate}";
                $notes = "Jadwal digeser dari tanggal {$origRangeStr} ke {$newRangeStr}";
            }

            // 2. Bersihkan tanggal yang tumpang tindih pada rentang baru
            $resOverlap = $this->removeDatesFromOverlappingRequests($nama, $canonicalNama, $allDates);
            $mergeYearRemoved($resOverlap['by_year']);

            // 3. Hitung kebutuhan & selisih kuota per tahun dari tanggal baru yang berstatus approved
            $isNewApprovedCuti = ($schedStatus !== 'PENDING') && $this->isQuotaCutiType($reqType);
            $addedByYear = [];
            if ($isNewApprovedCuti) {
                foreach ($this->groupDatesByYear($allDates) as $yr => $yrDates) {
                    $addedByYear[$yr] = [
                        'days'   => count($yrDates),
                        'ctd'    => $reqType === 'CTD' ? count($yrDates) : 0,
                        'months' => $this->buildMonthCountMap($yrDates),
                    ];
                }
            }

            $allAffectedYears = array_values(array_unique(array_merge(array_keys($removedByYear), array_keys($addedByYear))));
            sort($allAffectedYears);
            $quotaUpdates = [];

            foreach ($allAffectedYears as $yr) {
                $kuotaYr = ((int)$yr === $primaryYear)
                    ? $kuota
                    : $this->ensureKuotaForNaker($canonicalNama, $user, $layanan, (int)$yr);

                $rem = $removedByYear[$yr] ?? ['days' => 0, 'ctd' => 0, 'months' => []];
                $add = $addedByYear[$yr] ?? ['days' => 0, 'ctd' => 0, 'months' => []];
                $deltaDays = $add['days'] - $rem['days'];
                $deltaCtd = $add['ctd'] - $rem['ctd'];

                if ($deltaDays > 0 && $reqType === 'CUTI_TAHUNAN' && $kuotaYr->sisa_cuti < $deltaDays) {
                    DB::rollBack();
                    return response()->json([
                        'message' => "Sisa kuota cuti {$kuotaYr->nama} tahun {$yr} tidak mencukupi (tersisa {$kuotaYr->sisa_cuti} hari, dibutuhkan tambahan {$deltaDays} hari)."
                    ], 422);
                }

                $monthDiff = [];
                foreach (array_unique(array_merge(array_keys($rem['months']), array_keys($add['months']))) as $mName) {
                    $diff = ($add['months'][$mName] ?? 0) - ($rem['months'][$mName] ?? 0);
                    if ($diff !== 0) {
                        $monthDiff[$mName] = $diff;
                    }
                }

                if ($deltaDays !== 0 || $deltaCtd !== 0 || !empty($monthDiff)) {
                    $quotaUpdates[] = [$kuotaYr, $deltaDays, $deltaCtd, $monthDiff];
                }
            }

            // Buat 1 batch record CutiRequest mencakup seluruh tanggal ini
            sort($allDates);
            CutiRequest::create([
                'user_id'             => $user?->id ?? $kuota->user_id,
                'nama'                => $canonicalNama,
                'layanan'             => $layanan,
                'request_type'        => $reqType,
                'start_date'          => $allDates[0],
                'end_date'            => end($allDates),
                'dates_requested'     => $allDates,
                'dates_approved'      => $datesApproved,
                'total_days'          => count($allDates),
                'alasan'              => $notes ?: ($isShifted ? 'Jadwal digeser melalui Matriks DC' : 'Diatur langsung melalui Matriks Jadwal DC'),
                'status'              => $dbStatus,
                'company_approved'    => $companyApproved,
                'company_approved_at' => $companyApprovedAt,
                'company_approved_by' => $companyApprovedBy,
                'company_notes'       => $companyApproved ? $notes : null,
                'switch_notes'        => (!$companyApproved && ($schedStatus === 'FORECAST' || $isShifted)) ? $notes : null,
                'approved_by'         => $approvedBy,
                'approved_at'         => $approvedAt,
            ]);

            foreach ($quotaUpdates as [$kuotaYr, $deltaDays, $deltaCtd, $monthDiff]) {
                $this->applyKuotaDelta($kuotaYr, $deltaDays, $deltaCtd, $monthDiff);
            }

            DB::commit();

            $rangeStr = count($allDates) > 1 ? "{$startDate} s/d {$endDate} (" . count($allDates) . " hari)" : $startDate;
            $msg = $isShifted
                ? "Jadwal {$nama} berhasil digeser dari {$origStart} ke {$rangeStr} [{$reqType} • {$schedStatus}]. State tanggal awal telah otomatis dipindahkan."
                : "Jadwal {$nama} pada {$rangeStr} berhasil diperbarui [{$reqType} • {$schedStatus}].";

            return response()->json([
                'success' => true,
                'message' => $msg,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memperbarui jadwal: ' . $e->getMessage()], 422);
        }
    }

    /**
     * Hitung ulang kuota cuti tahunan per tahun berdasarkan tanggal approved aktual.
     */
    protected function recalculateCutiKuota(string $nama, ?int $tahun = null): void
    {
        $norm = $this->normalizeName($nama);
        $kuotaQuery = CutiKuota::whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
        if ($tahun !== null) {
            $kuotaQuery->where('tahun', $tahun);
        }
        $kuotas = $kuotaQuery->get();
        if ($kuotas->isEmpty()) return;

        $cutiRequests = CutiRequest::whereRaw('LOWER(TRIM(nama)) = ?', [$norm])
            ->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->whereIn('request_type', self::QUOTA_CUTI_TYPES)
            ->get();

        $rules = $this->ruleService->getRules();

        foreach ($kuotas as $kuota) {
            $yr = (int)$kuota->tahun;
            $totalDays = 0;
            $totalCtd = 0;
            $usageDates = [];

            foreach ($cutiRequests as $cr) {
                $dates = $this->extractRequestDates($cr, true);
                foreach ($dates as $dStr) {
                    if ((int)date('Y', strtotime($dStr)) === $yr) {
                        $totalDays++;
                        $usageDates[] = $dStr;
                        if ($cr->request_type === 'CTD') {
                            $totalCtd++;
                        }
                    }
                }
            }

            $eval = $this->ruleService->evaluateKuota($kuota, $rules);
            $hakCuti = (int)$eval['hak_cuti'];

            $kuota->hak_cuti = $hakCuti;
            $kuota->cuti_diambil = $totalDays;
            $kuota->sisa_cuti = max(0, $hakCuti - $totalDays);
            $kuota->total_ctd = $totalCtd;
            $kuota->monthly_usage = $this->buildMonthCountMap($usageDates);
            $kuota->status_cuti = $this->ruleService->computeStatusLabel($eval['eligible'], $kuota->sisa_cuti);
            $kuota->keterangan = $kuota->status_cuti;
            $kuota->save();
        }
    }

    /**
     * Ambil konfigurasi kuota cuti & daftar naker yang belum memenuhi syarat (sorotan utama).
     */
    public function getSettings(Request $request): JsonResponse
    {
        $period = $this->getSubmissionPeriodWib();

        // Agent / TS hanya boleh melihat aturan umum, bukan data kuota naker lain
        if (!$this->isCutiManager($request->user())) {
            return response()->json([
                'rules'             => $this->ruleService->getRules(),
                'submission_period' => $period,
            ]);
        }

        $tahun = $this->resolveRequestYear($request);
        $this->syncOperationalUsersKuota($tahun);
        $rules = $this->ruleService->getRules();
        $all = CutiKuota::with('user')->where('tahun', $tahun)->orderBy('nama', 'asc')->get()
            ->filter(fn($c) => $this->ruleService->isOperationalKuota($c, $c->user))
            ->values();

        $total = $all->count();
        $ineligibleRows = $all->filter(fn($c) => (int)$c->hak_cuti <= 0 || $c->is_below_min_tenure);
        $ineligible = $ineligibleRows->count();
        $customCount = $all->filter(fn($c) => $c->custom_hak_cuti !== null && (int)$c->hak_cuti > 0 && (int)$c->custom_hak_cuti !== (int)$rules['annual_quota'])->count();
        $missingTmt = $all->filter(fn($c) => empty($c->join_date))->count();
        $layanans = $all->pluck('layanan')
            ->merge(User::query()->pluck('jabatan'))
            ->map(fn($l) => $this->ruleService->normalizeLayananKey((string)$l))
            ->filter(fn($l) => $l !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        return response()->json([
            'tahun'             => $tahun,
            'submission_period' => $period,
            'rules'             => $rules,
            'layanans'          => $layanans,
            'summary'           => [
                'total_naker'       => $total,
                'eligible_count'    => $total - $ineligible,
                'ineligible_count'  => $ineligible,
                'custom_count'      => $customCount,
                'missing_tmt_count' => $missingTmt,
            ],
            'ineligible_nakers' => $ineligibleRows->values()->map(fn($k) => $this->ruleService->decorateKuotaForApi($k, $rules))->all(),
        ]);
    }

    /**
     * Simpan setting kuota & rules masa kerja minimal (khusus DC / SPV / Admin).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengubah setting kuota cuti.'], 403);
        }

        $validated = $request->validate([
            'annual_quota'                => ['sometimes', 'integer', 'min:0', 'max:60'],
            'min_tenure_enabled'          => ['nullable', 'boolean'],
            'min_tenure_months'           => ['sometimes', 'integer', 'min:0', 'max:120'],
            'null_join_date_eligible'     => ['nullable', 'boolean'],
            'allow_req_off_below_tenure'  => ['nullable', 'boolean'],
            'submission_window_start_day' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'submission_window_end_day'   => ['sometimes', 'integer', 'min:1', 'max:31'],
            'submission_window_mode'      => ['sometimes', 'string', 'in:SCHEDULED,OPEN,CLOSED'],
            'daily_quota_mode'            => ['sometimes', 'string', 'in:AUTO_RATIO,FIXED,UNLIMITED'],
            'daily_quota_fixed_max'       => ['sometimes', 'integer', 'min:1', 'max:100'],
            'daily_quota_ratio_divisor'   => ['sometimes', 'integer', 'min:1', 'max:100'],
            'daily_quota_by_layanan'      => ['nullable', 'array'],
            'daily_quota_by_layanan.*'    => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        if (empty($validated)) {
            $request->validate([
                'annual_quota'      => ['required', 'integer', 'min:0', 'max:60'],
                'min_tenure_months' => ['required', 'integer', 'min:0', 'max:120'],
            ]);
        }

        if (array_key_exists('min_tenure_months', $validated) && !array_key_exists('min_tenure_enabled', $validated)) {
            $validated['min_tenure_enabled'] = (int)$validated['min_tenure_months'] > 0;
        }

        $rules = $this->ruleService->updateRules($validated);

        return response()->json([
            'message'           => 'Setting jatah kuota cuti & jadwal buka-tutup pengajuan berhasil disimpan.',
            'rules'             => $rules,
            'submission_period' => $this->getSubmissionPeriodWib(),
        ]);
    }

    /**
     * Sesuaikan status masa kerja (< 1 tahun / >= 1 tahun), jatah kuota khusus, atau TMT naker.
     */
    public function updateNakerTenure(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengatur jatah kuota naker.'], 403);
        }

        $validated = $request->validate([
            'items'                       => ['nullable', 'array', 'min:1'],
            'items.*.kuota_id'            => ['nullable', 'integer'],
            'items.*.user_id'             => ['nullable', 'integer'],
            'items.*.nama'                => ['nullable', 'string', 'max:255'],
            'items.*.join_date'           => ['nullable', 'date'],
            'items.*.is_below_min_tenure' => ['nullable', 'boolean'],
            'items.*.custom_hak_cuti'     => ['nullable', 'integer', 'min:0', 'max:60'],
            'items.*.reset_to_standard'   => ['nullable', 'boolean'],
            'kuota_id'                    => ['nullable', 'integer'],
            'user_id'                     => ['nullable', 'integer'],
            'nama'                        => ['nullable', 'string', 'max:255'],
            'join_date'                   => ['nullable', 'date'],
            'is_below_min_tenure'         => ['nullable', 'boolean'],
            'custom_hak_cuti'             => ['nullable', 'integer', 'min:0', 'max:60'],
            'reset_to_standard'           => ['nullable', 'boolean'],
        ]);

        if (!empty($validated['items'])) {
            $items = $validated['items'];
        } else {
            $single = [];
            foreach (['kuota_id', 'user_id', 'nama', 'join_date', 'is_below_min_tenure', 'custom_hak_cuti', 'reset_to_standard'] as $f) {
                if ($request->has($f)) {
                    $single[$f] = $validated[$f] ?? null;
                }
            }
            $items = [$single];
        }

        $rules = $this->ruleService->getRules();
        $fallbackYear = $this->resolveRequestYear($request);
        $updatedRows = [];

        DB::beginTransaction();
        try {
            foreach ($items as $item) {
                $kuota = null;
                if (!empty($item['kuota_id'])) {
                    $kuota = CutiKuota::find($item['kuota_id']);
                }
                if (!$kuota && !empty($item['user_id'])) {
                    $kuota = CutiKuota::where('tahun', $fallbackYear)->where('user_id', $item['user_id'])->first();
                }
                if (!$kuota && !empty($item['nama'])) {
                    $norm = $this->normalizeName($item['nama']);
                    $kuota = CutiKuota::where('tahun', $fallbackYear)->whereRaw('LOWER(TRIM(nama)) = ?', [$norm])->first();
                }

                $user = null;
                if (!empty($item['user_id'])) {
                    $user = User::with('roles')->find($item['user_id']);
                } elseif ($kuota?->user_id) {
                    $user = User::with('roles')->find($kuota->user_id);
                } elseif (!empty($item['nama'])) {
                    $user = $this->ruleService->resolveMatchedUser($item['nama']);
                }

                if (!$kuota && ($user || !empty($item['nama']))) {
                    $kuota = $this->ensureKuotaForNaker(
                        $user?->name ?: (string)$item['nama'],
                        $user,
                        $user?->jabatan,
                        $fallbackYear
                    );
                }

                if (!$kuota) {
                    continue;
                }

                $sharedFields = [];
                if (array_key_exists('join_date', $item)) {
                    $joinDate = $this->ruleService->parseJoinDate($item['join_date']);
                    $kuota->join_date = $joinDate;
                    $sharedFields['join_date'] = $joinDate;
                    if ($user) {
                        $user->join_date = $joinDate;
                        $user->save();
                    }
                }

                if (!empty($item['reset_to_standard'])) {
                    $kuota->is_below_min_tenure = false;
                    $kuota->custom_hak_cuti = null;
                    $sharedFields['is_below_min_tenure'] = false;
                    $sharedFields['custom_hak_cuti'] = null;
                } else {
                    if (array_key_exists('is_below_min_tenure', $item)) {
                        $below = (bool)$item['is_below_min_tenure'];
                        $kuota->is_below_min_tenure = $below;
                        if ($below) {
                            $kuota->custom_hak_cuti = null;
                        } elseif (!array_key_exists('custom_hak_cuti', $item)) {
                            $tmtCheck = $this->ruleService->evaluateEligibility($kuota->join_date, $rules, null, false, null);
                            $kuota->custom_hak_cuti = $tmtCheck['eligible'] ? null : (int)$rules['annual_quota'];
                        }
                        $sharedFields['is_below_min_tenure'] = $kuota->is_below_min_tenure;
                        $sharedFields['custom_hak_cuti'] = $kuota->custom_hak_cuti;
                    }

                    if (array_key_exists('custom_hak_cuti', $item)) {
                        $cHak = $item['custom_hak_cuti'];
                        $kuota->custom_hak_cuti = $cHak === null ? null : max(0, min(60, (int)$cHak));
                        if ($kuota->custom_hak_cuti !== null && $kuota->custom_hak_cuti > 0) {
                            $kuota->is_below_min_tenure = false;
                        }
                        $sharedFields['custom_hak_cuti'] = $kuota->custom_hak_cuti;
                        $sharedFields['is_below_min_tenure'] = $kuota->is_below_min_tenure;
                    }
                }

                $eval = $this->ruleService->evaluateKuota($kuota, $rules);
                $expectedHak = (int)$eval['hak_cuti'];
                $diambil = max(0, (int)$kuota->cuti_diambil);
                $expectedSisa = max(0, $expectedHak - $diambil);
                $status = $this->ruleService->computeStatusLabel($eval['eligible'], $expectedSisa);

                $kuota->hak_cuti = $expectedHak;
                $kuota->sisa_cuti = $expectedSisa;
                $kuota->status_cuti = $status;
                $kuota->keterangan = $status;
                if ($user && !$kuota->user_id) {
                    $kuota->user_id = $user->id;
                }
                $kuota->save();

                if (!empty($sharedFields)) {
                    $this->syncSiblingKuotaFields($kuota, $sharedFields, true, $rules);
                }

                $updatedRows[] = $this->ruleService->decorateKuotaForApi($kuota, $rules);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal menyimpan penyesuaian kuota naker: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'message' => count($updatedRows) > 1
                ? count($updatedRows) . ' data jatah kuota naker berhasil diperbarui.'
                : 'Penyesuaian jatah kuota naker berhasil disimpan.',
            'data'    => count($updatedRows) === 1 ? $updatedRows[0] : $updatedRows,
        ]);
    }

    /**
     * ACC Perusahaan (Forecast -> Jadwal Actual)
     */
    public function batchApproveCompany(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        if (!$this->isCutiManager($currentUser)) {
            return response()->json(['message' => 'Hanya petugas Desk Control (DC), SPV, atau Admin yang berhak mengesahkan jadwal Actual.'], 403);
        }

        $nowWib = Carbon::now('Asia/Jakarta');
        $month = (int)$request->input('month', $nowWib->month);
        $year = (int)$request->input('year', $nowWib->year);
        $requestIds = $request->input('request_ids');

        $query = CutiRequest::whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->where('company_approved', false);

        if (!empty($requestIds) && is_array($requestIds)) {
            $query->whereIn('id', $requestIds);
        } else {
            $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $dtEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth();
            $query->where(function ($q) use ($dtStart, $dtEnd) {
                $q->whereBetween('start_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhere(function ($sub) use ($dtStart, $dtEnd) {
                      $sub->where('start_date', '<=', $dtStart->format('Y-m-d'))
                          ->where('end_date', '>=', $dtEnd->format('Y-m-d'));
                  });
            });
        }

        $count = $query->update([
            'company_approved'    => true,
            'company_approved_at' => now(),
            'company_approved_by' => $currentUser?->id,
            'company_notes'       => $request->input('notes') ?: 'Disetujui Resmi oleh Manajemen Perusahaan',
        ]);

        return response()->json([
            'success'        => true,
            'message'        => "Berhasil mengesahkan {$count} jadwal Forecast menjadi Jadwal Actual (ACC Perusahaan).",
            'affected_count' => $count,
        ]);
    }

    /**
     * Perbarui identitas operasional Naker (No Akun Finger, Team Leader, Gender, Layanan)
     * secara satuan maupun massal per Layanan, tersinkronisasi antara CutiKuota dan User.
     */
    public function updateNakerProfile(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengubah profil operasional naker.'], 403);
        }

        $validated = $request->validate([
            'kuota_id'     => ['nullable', 'integer'],
            'user_id'      => ['nullable', 'integer'],
            'nama'         => ['nullable', 'string', 'max:255'],
            'finger_id'    => ['nullable', 'string', 'max:50'],
            'team_leader'  => ['nullable', 'string', 'max:255'],
            'gender'       => ['nullable', 'string', 'max:30'],
            'layanan'      => ['nullable', 'string', 'max:255'],
            'bulk_layanan' => ['nullable', 'string', 'max:255'],
            'reactivate'   => ['nullable', 'boolean'],
        ]);

        $fallbackYear = $this->resolveRequestYear($request);

        // Mode Bulk Team Leader per Layanan
        if (!empty($validated['bulk_layanan'])) {
            $this->syncOperationalUsersKuota($fallbackYear);
            $targetLayanan = trim((string)$validated['bulk_layanan']);
            $tlVal = trim((string)($validated['team_leader'] ?? '')) ?: null;

            $kuotas = CutiKuota::where('tahun', '>=', $this->currentWibYear())
                ->where('layanan', $targetLayanan)
                ->get();

            $updated = 0;
            $updatedUserIds = [];
            DB::beginTransaction();
            try {
                foreach ($kuotas as $k) {
                    $k->team_leader = $tlVal;
                    $k->save();
                    if ((int)$k->tahun === $fallbackYear) {
                        $updated++;
                    }
                    if ($k->user_id) {
                        $updatedUserIds[] = $k->user_id;
                    }
                }
                if (!empty($updatedUserIds)) {
                    User::whereIn('id', array_values(array_unique($updatedUserIds)))->update(['team_leader' => $tlVal]);
                }
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                return response()->json(['message' => 'Gagal menerapkan Team Leader massal: ' . $e->getMessage()], 422);
            }

            return response()->json([
                'success'        => true,
                'affected_count' => $updated,
                'message'        => $tlVal
                    ? "Team Leader '{$tlVal}' berhasil ditetapkan ke {$updated} naker pada layanan {$targetLayanan}."
                    : "Team Leader dikosongkan untuk {$updated} naker pada layanan {$targetLayanan}.",
            ]);
        }

        // Mode Single Naker
        $kuota = null;
        if (!empty($validated['kuota_id'])) {
            $kuota = CutiKuota::find($validated['kuota_id']);
        }
        if (!$kuota && !empty($validated['user_id'])) {
            $kuota = CutiKuota::where('tahun', $fallbackYear)->where('user_id', $validated['user_id'])->first();
        }
        if (!$kuota && !empty($validated['nama'])) {
            $norm = $this->normalizeName($validated['nama']);
            $kuota = CutiKuota::where('tahun', $fallbackYear)->whereRaw('LOWER(TRIM(nama)) = ?', [$norm])->first();
        }

        $user = null;
        if (!empty($validated['user_id'])) {
            $user = User::with('roles')->find($validated['user_id']);
        } elseif ($kuota?->user_id) {
            $user = User::with('roles')->find($kuota->user_id);
        } elseif (!empty($validated['nama'])) {
            $user = $this->ruleService->resolveMatchedUser($validated['nama']);
        }

        if (!$kuota && ($user || !empty($validated['nama']))) {
            $kuota = $this->ensureKuotaForNaker(
                $user?->name ?: (string)$validated['nama'],
                $user,
                $validated['layanan'] ?? $user?->jabatan,
                $fallbackYear
            );
        }

        if (!$kuota) {
            return response()->json(['message' => 'Data naker tidak ditemukan.'], 404);
        }

        DB::beginTransaction();
        try {
            $oldLayanan = trim((string)($user?->jabatan ?: $kuota->layanan));
            $oldTl = trim((string)($user?->team_leader ?: $kuota->team_leader));
            $oldRole = $user?->roles->first()?->name;

            $sharedProfileFields = [];
            if (array_key_exists('finger_id', $validated)) {
                $finger = trim((string)($validated['finger_id'] ?? '')) ?: null;
                $kuota->finger_id = $finger;
                $sharedProfileFields['finger_id'] = $finger;
                if ($user) {
                    $user->finger_id = $finger;
                }
            }
            if (array_key_exists('team_leader', $validated)) {
                $tl = trim((string)($validated['team_leader'] ?? '')) ?: null;
                $kuota->team_leader = $tl;
                $sharedProfileFields['team_leader'] = $tl;
                if ($user) {
                    $user->team_leader = $tl;
                }
            }
            if (array_key_exists('gender', $validated) && trim((string)($validated['gender'] ?? '')) !== '') {
                $g = $this->ruleService->normalizeGender($validated['gender']);
                if ($g !== null) {
                    $kuota->gender = $g;
                    $sharedProfileFields['gender'] = $g;
                    if ($user) {
                        $user->gender = $g;
                    }
                }
            }
            if (!empty($validated['layanan'])) {
                $lay = trim((string)$validated['layanan']);
                $kuota->layanan = $lay;
                $sharedProfileFields['layanan'] = $lay;
                if ($user) {
                    $user->jabatan = $lay;
                }
            }

            if ($request->boolean('reactivate', false)) {
                $this->ruleService->reactivateResignedNaker($user, (string)$kuota->nama, $request->user()?->name, $validated['layanan'] ?? null);
                $kuota->refresh();
            }

            $newLayanan = trim((string)$kuota->layanan);
            $newTl = trim((string)$kuota->team_leader);
            $layChanged = $newLayanan !== '' && strcasecmp($oldLayanan, $newLayanan) !== 0;
            $tlChanged = $newTl !== '' && strcasecmp($oldTl, $newTl) !== 0;

            if ($user && ($layChanged || $tlChanged) && !$request->boolean('reactivate', false)) {
                $this->ruleService->appendUserPlotingHistory($user, [
                    'event_type'   => $layChanged ? 'layanan_changed' : 'tl_changed',
                    'source'       => 'manual_dc',
                    'from_jabatan' => $oldLayanan !== '' ? $oldLayanan : null,
                    'to_jabatan'   => $newLayanan !== '' ? $newLayanan : null,
                    'from_role'    => $oldRole,
                    'to_role'      => $oldRole,
                    'from_tl'      => $oldTl !== '' ? $oldTl : null,
                    'to_tl'        => $newTl !== '' ? $newTl : null,
                    'notes'        => $layChanged
                        ? "Diubah manual DC: {$oldLayanan} → {$newLayanan}"
                        : "Team Leader diubah DC: {$oldTl} → {$newTl}",
                    'changed_by'   => $request->user()?->name,
                ], false);
            }

            if ($user) {
                if (!$kuota->user_id) {
                    $kuota->user_id = $user->id;
                }
                $user->save();
            }
            $kuota->save();
            if (!empty($sharedProfileFields)) {
                $this->syncSiblingKuotaFields($kuota, $sharedProfileFields, false);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memperbarui profil naker: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Data operasional {$kuota->nama} berhasil diperbarui.",
            'data'    => $this->ruleService->decorateKuotaForApi($kuota, null, $user),
        ]);
    }

    /**
     * Pemilihan naker dari list di menu Perubahan & Mutasi untuk menetapkan status:
     * sudah_resign | akan_resign | pemutusan_mendadak atau mengaktifkan kembali (reactivate).
     */
    public function updateNakerResignStatus(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat mengubah status resign atau pemutusan naker.',
            ], 403);
        }

        $validated = $request->validate([
            'action'              => ['required', 'in:set_resign,reactivate'],
            'nakers'              => ['required', 'array', 'min:1', 'max:200'],
            'nakers.*.user_id'    => ['nullable', 'integer'],
            'nakers.*.kuota_id'   => ['nullable', 'integer'],
            'nakers.*.nama'       => ['required', 'string', 'max:255'],
            'nakers.*.layanan'    => ['nullable', 'string', 'max:255'],
            'resign_type'         => ['nullable', 'required_if:action,set_resign', 'in:sudah_resign,akan_resign,pemutusan_mendadak'],
            'effective_year'      => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'effective_month'     => ['nullable', 'integer', 'min:1', 'max:12'],
            'effective_date'      => ['nullable', 'date'],
            'reason'              => ['nullable', 'string', 'max:240'],
        ]);

        $action = $validated['action'];
        $resignType = $validated['resign_type'] ?? null;
        $nowWib = Carbon::now('Asia/Jakarta');
        $caller = $request->user();
        $callerName = $caller?->name;

        $effectiveDateStr = !empty($validated['effective_date'])
            ? Carbon::parse($validated['effective_date'])->format('Y-m-d')
            : null;

        if (!empty($validated['effective_year']) && !empty($validated['effective_month'])) {
            $effYear = (int)$validated['effective_year'];
            $effMonth = (int)$validated['effective_month'];
        } elseif ($effectiveDateStr) {
            $parsedDate = Carbon::parse($effectiveDateStr);
            $effYear = (int)$parsedDate->year;
            $effMonth = (int)$parsedDate->month;
        } elseif ($resignType === 'akan_resign') {
            $next = $nowWib->copy()->startOfMonth()->addMonth();
            $effYear = (int)$next->year;
            $effMonth = (int)$next->month;
        } else {
            // sudah_resign / pemutusan_mendadak langsung efektif di bulan berjalan
            $effYear = (int)$nowWib->year;
            $effMonth = (int)$nowWib->month;
        }

        // Stored (resigned_year, resigned_month) = bulan sebelum bulan efektif tereliminasi
        $lastActiveCarbon = Carbon::createFromDate($effYear, $effMonth, 1)->subMonth();
        $storedYear = (int)$lastActiveCarbon->year;
        $storedMonth = (int)$lastActiveCarbon->month;

        $reason = isset($validated['reason']) && trim((string)$validated['reason']) !== ''
            ? trim((string)$validated['reason'])
            : null;

        $processed = 0;
        $skippedSelf = 0;

        DB::beginTransaction();
        try {
            foreach ($validated['nakers'] as $entry) {
                $kuota = !empty($entry['kuota_id']) ? CutiKuota::find((int)$entry['kuota_id']) : null;
                $targetUser = null;
                if (!empty($entry['user_id'])) {
                    $targetUser = User::with('roles')->find((int)$entry['user_id']);
                } elseif ($kuota?->user_id) {
                    $targetUser = User::with('roles')->find($kuota->user_id);
                }
                if (!$targetUser) {
                    $targetUser = $this->ruleService->resolveMatchedUser((string)$entry['nama']);
                }

                if ($targetUser && $caller && $targetUser->id === $caller->id && $action === 'set_resign') {
                    $skippedSelf++;
                    continue;
                }

                $namaTarget = $targetUser?->name ?: ($kuota?->nama ?: trim((string)$entry['nama']));
                $layananTarget = !empty($entry['layanan'])
                    ? trim((string)$entry['layanan'])
                    : ($targetUser?->jabatan ?: $kuota?->layanan);

                if ($action === 'reactivate') {
                    $this->ruleService->reactivateResignedNaker($targetUser, $namaTarget, $callerName, $layananTarget);
                    $processed++;
                } else {
                    $this->ruleService->markNakerResigned(
                        $targetUser,
                        $namaTarget,
                        $storedYear,
                        $storedMonth,
                        'manual_dc',
                        null,
                        $callerName,
                        $reason,
                        $resignType,
                        $effectiveDateStr
                    );
                    $processed++;
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal memperbarui status naker: ' . $e->getMessage(),
            ], 422);
        }

        if ($processed === 0 && $skippedSelf > 0) {
            return response()->json([
                'message' => 'Akun Anda sendiri tidak dapat ditandai resign atau pemutusan mendadak.',
            ], 422);
        }

        $effLabel = $this->ruleService->formatMonthYearLabel($effYear, $effMonth);
        $statusText = match ($resignType) {
            'sudah_resign'       => "Sudah Resign (efektif {$effLabel})",
            'akan_resign'        => "Akan Resign (tereliminasi mulai {$effLabel})",
            'pemutusan_mendadak' => "Pemutusan Mendadak oleh Perusahaan (efektif {$effLabel})",
            default              => 'Aktif Kembali',
        };

        return response()->json([
            'success'        => true,
            'affected_count' => $processed,
            'skipped_self'   => $skippedSelf,
            'message'        => $action === 'reactivate'
                ? "{$processed} naker berhasil diaktifkan kembali."
                : "{$processed} naker berhasil ditetapkan sebagai {$statusText}.",
        ]);
    }

    /**
     * Dashboard Analitik Digi DC:
     * a. Jumlah pengajuan cuti (per layanan & all / bulan)
     * b. Daftar naker & layanan yang mengajukan (tanggal) + distribusi column per tanggal
     * c. Statistik pengajuan cuti & OFF (diagram bulat) + persentase pengambilan cuti/CTD dari total naker
     * d. Trend pengambilan cuti bulanan (JAN-DES)
     */
    public function dcDashboard(Request $request): JsonResponse
    {
        $caller = $request->user();
        if (!$caller || !$this->isCutiManager($caller)) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengakses Dashboard Digi DC.',
            ], 403);
        }

        $nowWib = Carbon::now('Asia/Jakarta');
        $submissionPeriod = $this->getSubmissionPeriodWib();

        $month = (int)$request->input('month', $submissionPeriod['month']);
        if ($month < 1 || $month > 12) {
            $month = (int)$submissionPeriod['month'];
        }
        $year = (int)$request->input('year', $submissionPeriod['year']);
        if ($year < 2020 || $year > 2050) {
            $year = (int)$submissionPeriod['year'];
        }
        $trendYear = (int)$request->input('trend_tahun', $nowWib->year);
        if ($trendYear < 2020 || $trendYear > 2050) {
            $trendYear = (int)$nowWib->year;
        }

        $layananFilter = trim((string)$request->input('layanan', ''));
        $statusScope = strtoupper(trim((string)$request->input('status_scope', 'ALL')));
        if (!in_array($statusScope, ['ALL', 'PENDING', 'APPROVED'], true)) {
            $statusScope = 'ALL';
        }

        $this->syncOperationalUsersKuota($year);
        if ($trendYear !== $year) {
            $this->syncOperationalUsersKuota($trendYear);
        }

        $monthNamesFullId = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $monthKeys = ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
        $dayNamesMap = [
            'Sunday' => 'Min', 'Monday' => 'Sen', 'Tuesday' => 'Sel',
            'Wednesday' => 'Rab', 'Thursday' => 'Kam', 'Friday' => 'Jum', 'Saturday' => 'Sab',
        ];

        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $dtEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $daysInMonth = $dtStart->daysInMonth;

        $allKuotasYear = CutiKuota::with('user')->where('tahun', $year)->get()
            ->filter(function ($k) use ($year, $month) {
                if (!$this->ruleService->isOperationalKuota($k, $k->user)) {
                    return false;
                }
                $resY = $k->resigned_year ?: $k->user?->resigned_year;
                $resM = $k->resigned_month ?: $k->user?->resigned_month;
                return !$this->ruleService->isPeriodAfterResign($year, $month, $resY, $resM);
            })->values();
        $rules = $this->ruleService->getRules();

        $normCaller = $this->normalizeName($caller->name);
        $myKuotaRow = CutiKuota::where('tahun', $nowWib->year)
            ->where(function ($q) use ($caller, $normCaller) {
                $q->where('user_id', $caller->id);
                if ($normCaller !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normCaller]);
                }
            })
            ->first();

        $nakerLayananByNorm = [];
        $registeredNormsAll = [];
        $registeredNormsFiltered = [];
        $layananBuckets = [];

        foreach ($allKuotasYear as $k) {
            $norm = $this->normalizeName($k->nama);
            $lay = trim((string)$k->layanan);
            if ($lay === '' || str_starts_with($lay, '=')) {
                $lay = 'Tanpa Layanan';
            }
            $nakerLayananByNorm[$norm] = $lay;
            $registeredNormsAll[$norm] = $lay;

            if (!isset($layananBuckets[$lay])) {
                $layananBuckets[$lay] = $this->initLayananStatBucket($lay);
            }
            $layananBuckets[$lay]['total_naker']++;
            $layananBuckets[$lay]['registered_norms'][$norm] = true;

            if ($layananFilter === '' || $lay === $layananFilter) {
                $registeredNormsFiltered[$norm] = $lay;
            }
        }

        $allMonthReqsRaw = CutiRequest::query()
            ->whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->where(function ($q) use ($dtStart, $dtEnd) {
                $q->whereBetween('start_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                  ->orWhere(function ($sub) use ($dtStart, $dtEnd) {
                      $sub->where('start_date', '<=', $dtStart->format('Y-m-d'))
                          ->where('end_date', '>=', $dtEnd->format('Y-m-d'));
                  });
            })
            ->orderBy('start_date', 'asc')
            ->orderBy('nama', 'asc')
            ->get();

        $allSummaryBucket = $this->initLayananStatBucket('ALL', count($registeredNormsAll));
        $filteredSummaryBucket = $this->initLayananStatBucket(
            $layananFilter !== '' ? $layananFilter : 'ALL',
            count($registeredNormsFiltered)
        );

        $dailyRequests = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $cur = Carbon::createFromDate($year, $month, $d);
            $dayNameEn = $cur->format('l');
            $dailyRequests[$d] = [
                'day'            => $d,
                'date'           => $cur->format('Y-m-d'),
                'day_name'       => $dayNamesMap[$dayNameEn] ?? substr($dayNameEn, 0, 3),
                'is_weekend'     => in_array($dayNameEn, ['Saturday', 'Sunday'], true),
                'cuti_count'     => 0,
                'ctd_count'      => 0,
                'off_count'      => 0,
                'total_cuti_ctd' => 0,
                'total_all'      => 0,
            ];
        }

        $applicantList = [];

        foreach ($allMonthReqsRaw as $req) {
            if ($statusScope === 'PENDING' && $req->status !== 'PENDING') {
                continue;
            }
            if ($statusScope === 'APPROVED' && !in_array($req->status, ['APPROVED_SESUAI', 'APPROVED_SWITCH'], true)) {
                continue;
            }

            $preferApproved = ($req->status !== 'PENDING');
            $rawDates = $this->extractRequestDates($req, $preferApproved);
            $monthDates = [];
            foreach ($rawDates as $dStr) {
                $ts = strtotime($dStr);
                if ($ts !== false && (int)date('n', $ts) === $month && (int)date('Y', $ts) === $year) {
                    $monthDates[] = date('Y-m-d', $ts);
                }
            }
            $monthDates = array_values(array_unique($monthDates));
            sort($monthDates);

            if (empty($monthDates)) {
                continue;
            }

            $norm = $this->normalizeName($req->nama);
            $lay = trim((string)$req->layanan);
            if ($lay === '' || str_starts_with($lay, '=')) {
                $lay = $nakerLayananByNorm[$norm] ?? 'Tanpa Layanan';
            }

            if (!isset($layananBuckets[$lay])) {
                $layananBuckets[$lay] = $this->initLayananStatBucket($lay);
            }

            $tag = $this->mapMatrixTag($req->request_type);
            $dayCount = count($monthDates);

            $this->applyRequestToDashboardBucket($layananBuckets[$lay], $req, $tag, $dayCount, $norm);
            $this->applyRequestToDashboardBucket($allSummaryBucket, $req, $tag, $dayCount, $norm);

            if ($layananFilter !== '' && $lay !== $layananFilter) {
                continue;
            }

            $this->applyRequestToDashboardBucket($filteredSummaryBucket, $req, $tag, $dayCount, $norm);

            $dayInts = [];
            foreach ($monthDates as $md) {
                $dNum = (int)date('j', strtotime($md));
                $dayInts[] = $dNum;
                if (isset($dailyRequests[$dNum])) {
                    if ($tag === 'L') {
                        $dailyRequests[$dNum]['off_count']++;
                    } elseif ($tag === 'CTD') {
                        $dailyRequests[$dNum]['ctd_count']++;
                        $dailyRequests[$dNum]['total_cuti_ctd']++;
                    } else {
                        $dailyRequests[$dNum]['cuti_count']++;
                        $dailyRequests[$dNum]['total_cuti_ctd']++;
                    }
                    $dailyRequests[$dNum]['total_all']++;
                }
            }

            $applicantList[] = [
                'id'                  => $req->id,
                'nama'                => $req->nama,
                'layanan'             => $lay,
                'request_type'        => $req->request_type,
                'tag'                 => $tag,
                'type_label'          => $this->getRequestTypeLabelId($req->request_type),
                'status'              => $req->status,
                'company_approved'    => (bool)$req->company_approved,
                'dates'               => $monthDates,
                'days'                => $dayInts,
                'total_days_in_month' => $dayCount,
                'alasan'              => $req->alasan,
            ];
        }

        // Bangun daftar layanan bersih (tanpa formula atau kosong) & ringkasan per layanan
        $availableLayanans = collect(array_keys($layananBuckets))
            ->filter(fn($l) => $l !== 'Tanpa Layanan' && $l !== '' && !str_starts_with($l, '='))
            ->sort()
            ->values()
            ->all();

        $byLayananList = [];
        foreach ($layananBuckets as $layName => $b) {
            if ($layName === 'Tanpa Layanan' && $b['total_pengajuan'] === 0 && $b['total_naker'] === 0) {
                continue;
            }
            $byLayananList[] = $this->finalizeDashboardBucket($b);
        }
        usort($byLayananList, function ($a, $b) {
            if ($b['cuti_pengajuan'] !== $a['cuti_pengajuan']) {
                return $b['cuti_pengajuan'] <=> $a['cuti_pengajuan'];
            }
            if ($b['total_pengajuan'] !== $a['total_pengajuan']) {
                return $b['total_pengajuan'] <=> $a['total_pengajuan'];
            }
            return strcmp($a['layanan'], $b['layanan']);
        });

        $finalAllSummary = $this->finalizeDashboardBucket($allSummaryBucket);
        $finalFilteredSummary = $this->finalizeDashboardBucket($filteredSummaryBucket);

        // Statistik diagram column harian (bagian b)
        $dailyValues = array_values($dailyRequests);
        $sumCutiCtdDaily = array_sum(array_column($dailyValues, 'total_cuti_ctd'));
        $sumAllDaily = array_sum(array_column($dailyValues, 'total_all'));
        $peakCutiDay = null;
        $peakAllDay = null;
        foreach ($dailyValues as $dv) {
            if ($dv['total_cuti_ctd'] > 0 && (!$peakCutiDay || $dv['total_cuti_ctd'] > $peakCutiDay['count'])) {
                $peakCutiDay = ['day' => $dv['day'], 'date' => $dv['date'], 'count' => $dv['total_cuti_ctd']];
            }
            if ($dv['total_all'] > 0 && (!$peakAllDay || $dv['total_all'] > $peakAllDay['count'])) {
                $peakAllDay = ['day' => $dv['day'], 'date' => $dv['date'], 'count' => $dv['total_all']];
            }
        }

        // Statistik diagram bulat / persentase pengambilan dari total naker (bagian c)
        $denomNaker = max($finalFilteredSummary['total_naker'], $finalFilteredSummary['unique_naker_any']);
        $nakerCtdSet = $filteredSummaryBucket['naker_ctd_set'];
        $nakerCutiOnlySet = array_diff_key($filteredSummaryBucket['naker_cuti_ctsk_set'], $nakerCtdSet);
        $nakerCutiOrCtdSet = $filteredSummaryBucket['naker_cuti_all_set'];
        $nakerOffOnlySet = array_diff_key($filteredSummaryBucket['naker_off_set'], $nakerCutiOrCtdSet);

        $nakerCtdGroupCount = count($nakerCtdSet);
        $nakerCutiGroupCount = count($nakerCutiOnlySet);
        $nakerOffOnlyCount = count($nakerOffOnlySet);
        $nakerNoReqCount = max(0, $denomNaker - ($nakerCtdGroupCount + $nakerCutiGroupCount + $nakerOffOnlyCount));

        $pct = fn(int $cnt): float => $denomNaker > 0 ? min(100.0, round(($cnt / $denomNaker) * 100, 1)) : 0.0;

        $pieStats = [
            'total_naker'              => $denomNaker,
            'naker_cuti_ctd_count'     => count($nakerCutiOrCtdSet),
            'pct_cuti_ctd_of_naker'    => $pct(count($nakerCutiOrCtdSet)),
            'naker_cuti_group_count'   => $nakerCutiGroupCount,
            'pct_cuti_group'           => $pct($nakerCutiGroupCount),
            'naker_ctd_group_count'    => $nakerCtdGroupCount,
            'pct_ctd_group'            => $pct($nakerCtdGroupCount),
            'naker_off_only_count'     => $nakerOffOnlyCount,
            'pct_off_only'             => $pct($nakerOffOnlyCount),
            'naker_off_all_count'      => count($filteredSummaryBucket['naker_off_set']),
            'pct_off_all'              => $pct(count($filteredSummaryBucket['naker_off_set'])),
            'naker_no_request_count'   => $nakerNoReqCount,
            'pct_no_request'           => $pct($nakerNoReqCount),
            'days_breakdown'           => [
                'cuti_tahunan' => $finalFilteredSummary['days_cuti_tahunan'],
                'ctd'          => $finalFilteredSummary['days_ctd'],
                'ctsk'         => $finalFilteredSummary['days_ctsk'],
                'off'          => $finalFilteredSummary['days_off'],
                'total'        => $finalFilteredSummary['days_total'],
            ],
        ];

        // Trend pengambilan CUTI bulanan JAN - DES untuk $trendYear (bagian d)
        $trendKuotasQuery = CutiKuota::with('user')->where('tahun', $trendYear);
        if ($layananFilter !== '') {
            $trendKuotasQuery->where('layanan', $layananFilter);
        }
        $trendKuotas = $trendKuotasQuery->get()
            ->filter(fn($tk) => $this->ruleService->isOperationalKuota($tk, $tk->user))
            ->values();

        $trendStart = Carbon::createFromDate($trendYear, 1, 1)->startOfYear();
        $trendEnd = Carbon::createFromDate($trendYear, 12, 31)->endOfYear();

        $trendReqQuery = CutiRequest::query()
            ->whereIn('status', ['PENDING', 'APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->where(function ($q) use ($trendStart, $trendEnd) {
                $q->whereBetween('start_date', [$trendStart->format('Y-m-d'), $trendEnd->format('Y-m-d')])
                  ->orWhereBetween('end_date', [$trendStart->format('Y-m-d'), $trendEnd->format('Y-m-d')])
                  ->orWhere(function ($sub) use ($trendStart, $trendEnd) {
                      $sub->where('start_date', '<=', $trendStart->format('Y-m-d'))
                          ->where('end_date', '>=', $trendEnd->format('Y-m-d'));
                  });
            });
        if ($layananFilter !== '') {
            $trendReqQuery->where('layanan', $layananFilter);
        }
        $trendReqs = $trendReqQuery->get();

        $reqApprovedCutiByNakerMonth = [];
        $reqPendingCutiByMonth = array_fill(1, 12, 0);
        $reqCtdByMonth = array_fill(1, 12, 0);
        $reqOffByMonth = array_fill(1, 12, 0);
        $cutiNakersByMonth = array_fill(1, 12, []);
        $trendNakersSet = [];

        foreach ($trendReqs as $tr) {
            if ($statusScope === 'PENDING' && $tr->status !== 'PENDING') {
                continue;
            }
            if ($statusScope === 'APPROVED' && !in_array($tr->status, ['APPROVED_SESUAI', 'APPROVED_SWITCH'], true)) {
                continue;
            }

            $preferApp = ($tr->status !== 'PENDING');
            $dates = $this->extractRequestDates($tr, $preferApp);
            $normTr = $this->normalizeName($tr->nama);
            $tagTr = $this->mapMatrixTag($tr->request_type);

            foreach ($dates as $dStr) {
                $ts = strtotime($dStr);
                if ($ts === false || (int)date('Y', $ts) !== $trendYear) {
                    continue;
                }
                $mNum = (int)date('n', $ts);
                if ($tagTr === 'L') {
                    $reqOffByMonth[$mNum]++;
                } else {
                    if ($tr->status === 'PENDING') {
                        $reqPendingCutiByMonth[$mNum]++;
                    } else {
                        $reqApprovedCutiByNakerMonth[$normTr][$mNum] = ($reqApprovedCutiByNakerMonth[$normTr][$mNum] ?? 0) + 1;
                    }
                    if ($tagTr === 'CTD') {
                        $reqCtdByMonth[$mNum]++;
                    }
                    $cutiNakersByMonth[$mNum][$normTr] = true;
                    $trendNakersSet[$normTr] = true;
                }
            }
        }

        $kuotaUsageByNakerMonth = [];
        foreach ($trendKuotas as $tk) {
            $normTk = $this->normalizeName($tk->nama);
            $trendNakersSet[$normTk] = true;
            $usageMap = $tk->monthly_usage ?? [];
            for ($m = 1; $m <= 12; $m++) {
                $mKey = $monthKeys[$m - 1];
                $uVal = (isset($usageMap[$mKey]) && is_numeric($usageMap[$mKey])) ? max(0, (int)$usageMap[$mKey]) : 0;
                $kuotaUsageByNakerMonth[$normTk][$m] = max($kuotaUsageByNakerMonth[$normTk][$m] ?? 0, $uVal);
                if ($uVal > 0 && $statusScope !== 'PENDING') {
                    $cutiNakersByMonth[$m][$normTk] = true;
                }
            }
        }

        $monthlyTrend = [];
        $peakTrendMonth = null;
        for ($m = 1; $m <= 12; $m++) {
            $approvedCutiDays = 0;
            foreach (array_keys($trendNakersSet) as $normKey) {
                $fromReq = $reqApprovedCutiByNakerMonth[$normKey][$m] ?? 0;
                $fromKuota = $kuotaUsageByNakerMonth[$normKey][$m] ?? 0;
                $approvedCutiDays += max($fromReq, $fromKuota);
            }
            $pendingCutiDays = $reqPendingCutiByMonth[$m];

            if ($statusScope === 'PENDING') {
                $cutiDays = $pendingCutiDays;
                $effectiveApprovedDays = 0;
            } elseif ($statusScope === 'APPROVED') {
                $cutiDays = $approvedCutiDays;
                $effectiveApprovedDays = $approvedCutiDays;
            } else {
                $cutiDays = $approvedCutiDays + $pendingCutiDays;
                $effectiveApprovedDays = $approvedCutiDays;
            }

            $entry = [
                'month'               => $m,
                'key'                 => $monthKeys[$m - 1],
                'label'               => $monthNamesFullId[$m],
                'cuti_days'           => $cutiDays,
                'cuti_approved_days'  => $effectiveApprovedDays,
                'cuti_pending_days'   => $statusScope === 'APPROVED' ? 0 : $pendingCutiDays,
                'ctd_days'            => $reqCtdByMonth[$m],
                'off_days'            => $reqOffByMonth[$m],
                'unique_nakers_cuti'  => count($cutiNakersByMonth[$m]),
            ];
            $monthlyTrend[] = $entry;

            if ($cutiDays > 0 && (!$peakTrendMonth || $cutiDays > $peakTrendMonth['cuti_days'])) {
                $peakTrendMonth = [
                    'month'     => $m,
                    'key'       => $monthKeys[$m - 1],
                    'label'     => $monthNamesFullId[$m],
                    'cuti_days' => $cutiDays,
                ];
            }
        }

        return response()->json([
            'meta' => [
                'month'             => $month,
                'year'              => $year,
                'trend_year'        => $trendYear,
                'month_name'        => $monthNamesFullId[$month] . ' ' . $year,
                'days_in_month'     => $daysInMonth,
                'layanan'           => $layananFilter,
                'status_scope'      => $statusScope,
                'submission_period' => $submissionPeriod,
                'layanans'          => $availableLayanans,
            ],
            'my_kuota'       => $myKuotaRow ? $this->ruleService->decorateKuotaForApi($myKuotaRow, $rules, $caller) : null,
            'summary'        => [
                'all'      => $finalAllSummary,
                'filtered' => $finalFilteredSummary,
            ],
            'by_layanan'     => $byLayananList,
            'daily_requests' => $dailyValues,
            'daily_stats'    => [
                'avg_cuti_per_day' => $daysInMonth > 0 ? round($sumCutiCtdDaily / $daysInMonth, 2) : 0,
                'avg_all_per_day'  => $daysInMonth > 0 ? round($sumAllDaily / $daysInMonth, 2) : 0,
                'peak_cuti_day'    => $peakCutiDay,
                'peak_all_day'     => $peakAllDay,
            ],
            'applicant_list' => $applicantList,
            'pie_stats'      => $pieStats,
            'monthly_trend'  => [
                'year'       => $trendYear,
                'months'     => $monthlyTrend,
                'peak_month' => $peakTrendMonth,
                'total_year_cuti_days' => array_sum(array_column($monthlyTrend, 'cuti_days')),
                'total_year_ctd_days'  => array_sum(array_column($monthlyTrend, 'ctd_days')),
                'total_year_off_days'  => array_sum(array_column($monthlyTrend, 'off_days')),
            ],
        ]);
    }

    private function initLayananStatBucket(string $layanan, int $totalNaker = 0): array
    {
        return [
            'layanan'               => $layanan,
            'total_naker'           => $totalNaker,
            'registered_norms'      => [],
            'total_pengajuan'       => 0,
            'cuti_pengajuan'        => 0,
            'cuti_tahunan_pengajuan'=> 0,
            'ctd_pengajuan'         => 0,
            'ctsk_pengajuan'        => 0,
            'off_pengajuan'         => 0,
            'pending_count'         => 0,
            'approved_count'        => 0,
            'days_cuti_tahunan'     => 0,
            'days_ctd'              => 0,
            'days_ctsk'             => 0,
            'days_cuti_all'         => 0,
            'days_off'              => 0,
            'days_total'            => 0,
            'naker_cuti_ctsk_set'   => [],
            'naker_ctd_set'         => [],
            'naker_cuti_all_set'    => [],
            'naker_off_set'         => [],
            'naker_any_set'         => [],
        ];
    }

    private function applyRequestToDashboardBucket(array &$bucket, CutiRequest $req, string $tag, int $dayCount, string $normName): void
    {
        $bucket['total_pengajuan']++;
        if ($req->status === 'PENDING') {
            $bucket['pending_count']++;
        } else {
            $bucket['approved_count']++;
        }

        $bucket['naker_any_set'][$normName] = true;
        $bucket['days_total'] += $dayCount;

        if ($tag === 'L') {
            $bucket['off_pengajuan']++;
            $bucket['days_off'] += $dayCount;
            $bucket['naker_off_set'][$normName] = true;
        } else {
            $bucket['cuti_pengajuan']++;
            $bucket['days_cuti_all'] += $dayCount;
            $bucket['naker_cuti_all_set'][$normName] = true;

            if ($tag === 'CTD') {
                $bucket['ctd_pengajuan']++;
                $bucket['days_ctd'] += $dayCount;
                $bucket['naker_ctd_set'][$normName] = true;
            } elseif ($tag === 'CTSK') {
                $bucket['ctsk_pengajuan']++;
                $bucket['days_ctsk'] += $dayCount;
                $bucket['naker_cuti_ctsk_set'][$normName] = true;
            } else {
                $bucket['cuti_tahunan_pengajuan']++;
                $bucket['days_cuti_tahunan'] += $dayCount;
                $bucket['naker_cuti_ctsk_set'][$normName] = true;
            }
        }
    }

    private function finalizeDashboardBucket(array $bucket): array
    {
        $totalNaker = $bucket['total_naker'] > 0
            ? $bucket['total_naker']
            : count($bucket['registered_norms']);
        $uniqueCutiAll = count($bucket['naker_cuti_all_set']);
        $denom = max($totalNaker, count($bucket['naker_any_set']));
        $pctCutiNaker = $denom > 0 ? min(100.0, round(($uniqueCutiAll / $denom) * 100, 1)) : 0.0;

        return [
            'layanan'                => $bucket['layanan'],
            'total_naker'            => $totalNaker,
            'total_pengajuan'        => $bucket['total_pengajuan'],
            'cuti_pengajuan'         => $bucket['cuti_pengajuan'],
            'cuti_tahunan_pengajuan' => $bucket['cuti_tahunan_pengajuan'],
            'ctd_pengajuan'          => $bucket['ctd_pengajuan'],
            'ctsk_pengajuan'         => $bucket['ctsk_pengajuan'],
            'off_pengajuan'          => $bucket['off_pengajuan'],
            'pending_count'          => $bucket['pending_count'],
            'approved_count'         => $bucket['approved_count'],
            'days_cuti_tahunan'      => $bucket['days_cuti_tahunan'],
            'days_ctd'               => $bucket['days_ctd'],
            'days_ctsk'              => $bucket['days_ctsk'],
            'days_cuti_all'          => $bucket['days_cuti_all'],
            'days_off'               => $bucket['days_off'],
            'days_total'             => $bucket['days_total'],
            'unique_naker_cuti_ctd'  => $uniqueCutiAll,
            'unique_naker_off'       => count($bucket['naker_off_set']),
            'unique_naker_any'       => count($bucket['naker_any_set']),
            'pct_cuti_naker'         => $pctCutiNaker,
        ];
    }

    private function getRequestTypeLabelId(?string $type): string
    {
        return match ($type) {
            'REQ_OFF'         => 'Request OFF',
            'CTD'             => 'CTD (Mendadak)',
            'CTSK_MELAHIRKAN' => 'CTSK Melahirkan',
            'CTSK_MENIKAH'    => 'CTSK Menikah',
            default           => 'Cuti Tahunan',
        };
    }

    /**
     * Ambil profil, history perubahan layanan (ploting_history), dan history setiap jadwal final yg diupload untuk seorang naker.
     */
    public function nakerHistory(Request $request): JsonResponse
    {
        $caller = $request->user();
        $isManager = $this->isCutiManager($caller);

        $targetUser = null;
        $targetKuota = null;

        if ($isManager && ($request->filled('user_id') || $request->filled('kuota_id') || $request->filled('nama'))) {
            if ($request->filled('kuota_id')) {
                $targetKuota = CutiKuota::with('user')->find((int)$request->input('kuota_id'));
                $targetUser = $targetKuota?->user;
            }
            if (!$targetUser && $request->filled('user_id')) {
                $targetUser = User::with('roles')->find((int)$request->input('user_id'));
            }
            if (!$targetUser && $request->filled('nama')) {
                $targetUser = $this->ruleService->resolveMatchedUser((string)$request->input('nama'));
            }
            if (!$targetKuota) {
                $searchNama = $targetUser?->name ?: (string)$request->input('nama', '');
                $normSearch = $this->normalizeName($searchNama);
                $targetKuota = CutiKuota::query()
                    ->where(function ($q) use ($targetUser, $normSearch) {
                        if ($targetUser) {
                            $q->where('user_id', $targetUser->id);
                            if ($normSearch !== '') {
                                $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normSearch]);
                            }
                        } elseif ($normSearch !== '') {
                            $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normSearch]);
                        }
                    })
                    ->orderByDesc('tahun')
                    ->first();
            }
        } else {
            $targetUser = User::with('roles')->find($caller->id);
            $normSelf = $this->normalizeName($caller->name);
            $targetKuota = CutiKuota::where('user_id', $caller->id)
                ->orWhere(fn($q) => $normSelf !== '' ? $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normSelf]) : null)
                ->orderByDesc('tahun')
                ->first();
        }

        if (!$targetUser && !$targetKuota) {
            return response()->json(['message' => 'Data naker tidak ditemukan.'], 404);
        }

        $namaDisplay = $targetUser?->name ?: $targetKuota?->nama;
        $normNama = $this->normalizeName((string)$namaDisplay);
        $emailLocal = $targetUser?->email ? strtolower(trim(explode('@', $targetUser->email)[0] ?? '')) : '';

        $rawHistory = is_array($targetUser?->ploting_history) ? array_values($targetUser->ploting_history) : [];
        $layananHistory = array_reverse($rawHistory);

        // History setiap Jadwal Final yang pernah diupload untuk naker ini
        $entries = CutiFinalScheduleEntry::with('finalSchedule.uploader:id,name')
            ->where(function ($q) use ($targetUser, $normNama, $emailLocal) {
                $hasCond = false;
                if ($targetUser) {
                    $q->where('user_id', $targetUser->id);
                    $hasCond = true;
                }
                if ($normNama !== '') {
                    $hasCond ? $q->orWhere('norm_nama', $normNama) : $q->where('norm_nama', $normNama);
                    $hasCond = true;
                }
                if ($emailLocal !== '') {
                    $q->orWhereRaw('LOWER(TRIM(username_sip)) = ?', [$emailLocal]);
                }
            })
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('final_schedule_id')
            ->get();

        $latestScheduleIdByPeriod = [];
        $scheduleHistory = [];
        foreach ($entries as $e) {
            $ymKey = sprintf('%04d-%02d', $e->tahun, $e->bulan);
            $sched = $e->finalSchedule;
            $days = is_array($e->days) ? $e->days : [];
            $shiftCount = 0;
            $offCount = 0;
            $cutiCount = 0;
            $resignDays = 0;
            foreach ($days as $code) {
                $cat = FinalScheduleImportService::classifyShiftCode((string)$code);
                if ($cat === 'SHIFT' || $cat === 'TRAINING') {
                    $shiftCount++;
                } elseif ($cat === 'OFF') {
                    $offCount++;
                } elseif (in_array($cat, ['CUTI', 'CTD', 'CTSK'], true)) {
                    $cutiCount++;
                } elseif ($cat === 'RESIGN') {
                    $resignDays++;
                }
            }

            $isLatestUploadForPeriod = !isset($latestScheduleIdByPeriod[$ymKey]);
            $latestScheduleIdByPeriod[$ymKey] = true;

            $scheduleHistory[] = [
                'entry_id'          => $e->id,
                'final_schedule_id' => $e->final_schedule_id,
                'schedule_title'    => $sched?->title ?: ("Jadwal " . $this->ruleService->formatMonthYearLabel((int)$e->tahun, (int)$e->bulan)),
                'original_filename' => $sched?->original_filename,
                'uploaded_at'       => $sched?->created_at?->toIso8601String() ?: $e->created_at?->toIso8601String(),
                'uploader_name'     => $sched?->uploader?->name ?: 'Desk Control',
                'tahun'             => (int)$e->tahun,
                'bulan'             => (int)$e->bulan,
                'periode_label'     => $this->ruleService->formatMonthYearLabel((int)$e->tahun, (int)$e->bulan),
                'layanan'           => $e->layanan,
                'prev_layanan'      => $e->prev_layanan,
                'change_status'     => $e->change_status ?: 'tetap',
                'change_notes'      => $e->change_notes,
                'team_leader'       => $e->team_leader,
                'total_hari_kerja'  => $e->total_hari_kerja,
                'total_hari'        => $e->total_hari,
                'off_days'          => $offCount,
                'cuti_days'         => $cutiCount,
                'resign_days'       => $resignDays,
                'is_resigned'       => (bool)$e->is_resigned,
                'is_latest_period'  => $isLatestUploadForPeriod,
                'shift_summary'     => $e->shift_summary ?? [],
                'days'              => $days,
            ];
        }

        $resMeta = $this->ruleService->resolveResignMetadata($targetUser, $targetKuota);

        return response()->json([
            'profile' => [
                'user_id'                => $targetUser?->id,
                'nama'                   => $namaDisplay,
                'username_sip'           => $this->ruleService->resolveUsernameSip($targetUser, (string)$namaDisplay),
                'email'                  => $targetUser?->email,
                'role'                   => $targetUser?->roles->first()?->name,
                'layanan'                => $targetUser?->jabatan ?: $targetKuota?->layanan,
                'team_leader'            => $this->ruleService->resolveTeamLeader($targetKuota, $targetUser),
                'finger_id'              => $this->ruleService->resolveFingerId($targetKuota, $targetUser),
                'join_date'              => $targetUser?->join_date?->format('Y-m-d') ?: $targetKuota?->join_date?->format('Y-m-d'),
                'gender'                 => $this->ruleService->resolveGender($targetKuota, $targetUser),
                'is_resigned'            => $resMeta['is_resigned'],
                'eliminated_now'         => $resMeta['eliminated_now'],
                'resign_category'        => $resMeta['resign_category'],
                'effective_date'         => $resMeta['effective_date'],
                'resigned_year'          => $resMeta['resigned_year'],
                'resigned_month'         => $resMeta['resigned_month'],
                'resign_effective_label' => $resMeta['resign_effective_label'],
                'resign_reason'          => $targetUser?->resign_reason,
            ],
            'layanan_history'  => $layananHistory,
            'schedule_history' => $scheduleHistory,
        ]);
    }

    private function buildMonitoringDedupKey(int $userId, array $h, ?string $fallbackJabatan = null): string
    {
        $ev = strtolower(trim((string)($h['event_type'] ?? 'layanan_changed')));
        $fromLay = $h['from_jabatan'] ?? null;
        $toLay = $h['to_jabatan'] ?? $fallbackJabatan;

        return strtolower(
            $userId . '|' . $ev . '|' . ($h['resign_category'] ?? '') . '|'
            . ($fromLay ?? '') . '|' . ($toLay ?? '') . '|'
            . ($h['period_label'] ?? '') . '|' . ($h['effective_from'] ?? '')
        );
    }

    private function matchesMonitoringFilter(array $c, string $search, string $changeType, string $layananFilter): bool
    {
        if ($changeType !== '' && $changeType !== 'all') {
            if ($changeType === 'pindah_layanan' && !in_array($c['event_type'], ['layanan_changed', 'role_and_layanan_changed'], true)) {
                return false;
            } elseif ($changeType === 'resign' && !in_array($c['event_type'], ['resign', 'pemutusan_mendadak'], true)) {
                return false;
            } elseif ($changeType === 'role_changed' && !in_array($c['event_type'], ['role_changed', 'role_and_layanan_changed'], true)) {
                return false;
            } elseif ($changeType === 'baru' && $c['event_type'] !== 'baru') {
                return false;
            }
        }
        if ($layananFilter !== '') {
            $matchesLay = strtolower((string)($c['from_layanan'] ?? '')) === $layananFilter
                || strtolower((string)($c['to_layanan'] ?? '')) === $layananFilter;
            if (!$matchesLay) {
                return false;
            }
        }
        if ($search !== '') {
            $hay = strtolower(
                ($c['nama'] ?? '') . ' '
                . ($c['from_layanan'] ?? '') . ' '
                . ($c['to_layanan'] ?? '') . ' '
                . ($c['notes'] ?? '')
            );
            if (!str_contains($hay, $search)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Monitoring DC: daftar seluruh perubahan layanan, assesment role, naker baru, dan resign/tereliminasi.
     */
    public function monitoringChanges(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat melihat Monitoring Perubahan Naker.',
            ], 403);
        }

        $search = strtolower(trim((string)$request->input('search', '')));
        $changeType = strtolower(trim((string)$request->input('change_type', 'all')));
        $layananFilter = strtolower(trim((string)$request->input('layanan', '')));

        $users = User::with('roles')->orderBy('name')->get();
        $changes = [];
        $seenKeys = [];

        $pindahCount = 0;
        $resignCount = 0;
        $baruCount = 0;
        $roleCount = 0;

        foreach ($users as $u) {
            $hist = is_array($u->ploting_history) ? $u->ploting_history : [];
            $uRole = $u->roles->first()?->name ?: 'Agent';
            $uResMeta = $this->ruleService->resolveResignMetadata($u);
            foreach ($hist as $idx => $h) {
                $ev = strtolower(trim((string)($h['event_type'] ?? 'layanan_changed')));
                if ($ev === 'tl_changed' && empty($h['from_jabatan']) && empty($h['to_jabatan'])) {
                    continue;
                }

                $fromLay = $h['from_jabatan'] ?? null;
                $toLay = $h['to_jabatan'] ?? $u->jabatan;

                $dedupKey = $this->buildMonitoringDedupKey($u->id, $h, $u->jabatan);
                if (isset($seenKeys[$dedupKey])) {
                    continue;
                }
                $seenKeys[$dedupKey] = true;

                if (in_array($ev, ['resign', 'pemutusan_mendadak'], true)) {
                    $resignCount++;
                } elseif (in_array($ev, ['role_changed', 'role_and_layanan_changed'], true)) {
                    $roleCount++;
                    if (!empty($fromLay) && !empty($toLay) && strcasecmp($fromLay, $toLay) !== 0) {
                        $pindahCount++;
                    }
                } elseif ($ev === 'layanan_changed') {
                    $pindahCount++;
                } elseif ($ev === 'baru') {
                    $baruCount++;
                }

                $changes[] = [
                    'id'                      => "u-{$u->id}-{$idx}",
                    'hist_index'              => (int)$idx,
                    'user_id'                 => $u->id,
                    'nama'                    => $u->name,
                    'role'                    => $uRole,
                    'event_type'              => $ev,
                    'resign_category'         => $h['resign_category'] ?? null,
                    'effective_date'          => $h['effective_date'] ?? null,
                    'source'                  => $h['source'] ?? 'import_naker',
                    'from_layanan'            => $fromLay,
                    'to_layanan'              => $toLay,
                    'from_role'               => $h['from_role'] ?? null,
                    'to_role'                 => $h['to_role'] ?? null,
                    'period_label'            => $h['period_label'] ?? null,
                    'effective_from'          => $h['effective_from'] ?? null,
                    'notes'                   => $h['notes'] ?? null,
                    'changed_by'              => $h['changed_by'] ?? 'Sistem',
                    'changed_at'              => $h['changed_at'] ?? null,
                    'is_resigned'             => $uResMeta['is_resigned'],
                    'eliminated_now'          => $uResMeta['eliminated_now'],
                    'current_resign_category' => $uResMeta['resign_category'],
                    'resign_effective_label'  => $uResMeta['resign_effective_label'],
                ];
            }
        }

        // Urutkan terbaru lebih dulu
        usort($changes, function ($a, $b) {
            return strcmp((string)($b['changed_at'] ?? ''), (string)($a['changed_at'] ?? ''));
        });

        // Filter optional
        $filtered = array_values(array_filter(
            $changes,
            fn ($c) => $this->matchesMonitoringFilter($c, $search, $changeType, $layananFilter)
        ));

        return response()->json([
            'summary' => [
                'total_changes'        => count($changes),
                'pindah_layanan_count' => $pindahCount,
                'resign_count'         => $resignCount,
                'baru_count'           => $baruCount,
                'role_changed_count'   => $roleCount,
            ],
            'data' => $filtered,
        ]);
    }

    /**
     * Hapus 1 entri log histori perubahan & mutasi pada user tertentu (untuk membersihkan data testing).
     */
    public function deleteMonitoringChangeItem(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat menghapus log perubahan naker.',
            ], 403);
        }

        $validated = $request->validate([
            'user_id'        => ['required', 'integer', 'exists:users,id'],
            'hist_index'     => ['nullable', 'integer', 'min:0'],
            'event_type'     => ['nullable', 'string'],
            'resign_category'=> ['nullable', 'string'],
            'from_layanan'   => ['nullable', 'string'],
            'to_layanan'     => ['nullable', 'string'],
            'period_label'   => ['nullable', 'string'],
            'effective_from' => ['nullable', 'string'],
            'changed_at'     => ['nullable', 'string'],
        ]);

        $user = User::findOrFail((int)$validated['user_id']);
        $hist = is_array($user->ploting_history) ? $user->ploting_history : [];
        $targetIndex = isset($validated['hist_index']) ? (int)$validated['hist_index'] : null;

        $targetDedupKey = strtolower(
            $user->id . '|'
            . strtolower(trim((string)($validated['event_type'] ?? 'layanan_changed'))) . '|'
            . ($validated['resign_category'] ?? '') . '|'
            . ($validated['from_layanan'] ?? '') . '|'
            . ($validated['to_layanan'] ?? '') . '|'
            . ($validated['period_label'] ?? '') . '|'
            . ($validated['effective_from'] ?? '')
        );

        if ($targetIndex !== null && array_key_exists($targetIndex, $hist) && is_array($hist[$targetIndex])) {
            $targetDedupKey = $this->buildMonitoringDedupKey($user->id, $hist[$targetIndex], $user->jabatan);
        }

        $removed = 0;
        $remaining = [];
        foreach ($hist as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryDedup = $this->buildMonitoringDedupKey($user->id, $entry, $user->jabatan);
            $sameIndex = ($targetIndex !== null && (int)$idx === $targetIndex);
            $sameSig = ($entryDedup === $targetDedupKey);

            if ($sameIndex || $sameSig) {
                $removed++;
                continue;
            }
            $remaining[] = $entry;
        }

        if ($removed > 0) {
            $user->ploting_history = array_values($remaining);
            $user->save();
        }

        return response()->json([
            'success'       => true,
            'removed_count' => $removed,
            'message'       => $removed > 0
                ? "Log perubahan {$user->name} berhasil dihapus ({$removed} entri)."
                : 'Log perubahan tidak ditemukan atau sudah terhapus.',
        ]);
    }

    /**
     * Bersihkan log histori perubahan & mutasi (semua atau sesuai filter aktif) tanpa mengubah data akun aktif.
     */
    public function clearMonitoringChanges(Request $request): JsonResponse
    {
        if (!$this->isCutiManager($request->user())) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat membersihkan log perubahan naker.',
            ], 403);
        }

        $validated = $request->validate([
            'change_type' => ['nullable', 'string'],
            'search'      => ['nullable', 'string'],
            'layanan'     => ['nullable', 'string'],
        ]);

        $search = strtolower(trim((string)($validated['search'] ?? '')));
        $changeType = strtolower(trim((string)($validated['change_type'] ?? 'all')));
        $layananFilter = strtolower(trim((string)($validated['layanan'] ?? '')));

        $clearAll = ($changeType === '' || $changeType === 'all') && $search === '' && $layananFilter === '';
        $removedCount = 0;

        DB::transaction(function () use ($clearAll, $search, $changeType, $layananFilter, &$removedCount) {
            $users = User::whereNotNull('ploting_history')->get();

            foreach ($users as $u) {
                $hist = is_array($u->ploting_history) ? $u->ploting_history : [];
                if (empty($hist)) {
                    continue;
                }

                if ($clearAll) {
                    $removedCount += count($hist);
                    $u->ploting_history = [];
                    $u->save();
                    continue;
                }

                $kept = [];
                foreach ($hist as $h) {
                    if (!is_array($h)) {
                        continue;
                    }
                    $ev = strtolower(trim((string)($h['event_type'] ?? 'layanan_changed')));
                    $item = [
                        'nama'         => $u->name,
                        'event_type'   => $ev,
                        'from_layanan' => $h['from_jabatan'] ?? null,
                        'to_layanan'   => $h['to_jabatan'] ?? $u->jabatan,
                        'notes'        => $h['notes'] ?? null,
                    ];

                    if ($this->matchesMonitoringFilter($item, $search, $changeType, $layananFilter)) {
                        $removedCount++;
                        continue;
                    }
                    $kept[] = $h;
                }

                if (count($kept) !== count($hist)) {
                    $u->ploting_history = array_values($kept);
                    $u->save();
                }
            }
        });

        return response()->json([
            'success'       => true,
            'removed_count' => $removedCount,
            'message'       => $removedCount > 0
                ? "Berhasil menghapus {$removedCount} log perubahan & mutasi. Data akun & layanan user aktif tetap utuh."
                : 'Tidak ada log perubahan yang cocok untuk dihapus.',
        ]);
    }

    /**
     * Tampilkan atau unduh file evidence (PDF / Gambar hasil kompresi TinyIMG) milik permohonan cuti.
     */
    public function viewRequestEvidence(Request $request, CutiRequest $cutiRequest): BinaryFileResponse|JsonResponse
    {
        $user = $request->user() ?: auth('sanctum')->user();
        if (!$user && $request->filled('token')) {
            $token = PersonalAccessToken::findToken((string)$request->query('token'));
            if ($token) {
                $user = $token->tokenable;
            }
        }

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (!$this->isCutiManager($user) && !$this->isRequestOwnedByUser($cutiRequest, $user)) {
            return response()->json(['message' => 'Anda tidak memiliki izin melihat evidence permohonan ini.'], 403);
        }

        if (!$cutiRequest->evidence_path || !Storage::disk('public')->exists($cutiRequest->evidence_path)) {
            return response()->json(['message' => 'File evidence tidak ditemukan di server.'], 404);
        }

        $fullPath = Storage::disk('public')->path($cutiRequest->evidence_path);
        $rawName = $cutiRequest->evidence_original_name ?: basename($cutiRequest->evidence_path);
        $filename = str_replace(['"', "\r", "\n"], '', $rawName ?: 'evidence');
        $mimeType = $cutiRequest->evidence_mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');
        $forceDownload = $request->boolean('download', false);
        $isInline = !$forceDownload && (
            $request->boolean('inline', false)
            || strtolower((string)$mimeType) === 'application/pdf'
            || str_starts_with(strtolower((string)$mimeType), 'image/')
            || str_ends_with(strtolower($filename), '.pdf')
        );

        return response()->file($fullPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => ($isInline ? 'inline' : 'attachment') . '; filename="' . $filename . '"',
            'Cache-Control'       => 'private, max-age=3600',
        ]);
    }
}
