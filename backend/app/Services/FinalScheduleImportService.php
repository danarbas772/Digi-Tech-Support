<?php

namespace App\Services;

use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class FinalScheduleImportService
{
    public const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public const MONTH_SHORT_ID = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    public const DAY_NAMES_ID = [
        'Sunday' => 'Min', 'Monday' => 'Sen', 'Tuesday' => 'Sel',
        'Wednesday' => 'Rab', 'Thursday' => 'Kam', 'Friday' => 'Jum', 'Saturday' => 'Sab',
    ];

    private const SKIP_SHEET_PATTERNS = [
        '/^COVER/i',
        '/^DATA\s*BASE$/i',
        '/^DATABASE$/i',
        '/^DATA\s*CA$/i',
        '/^TEAM\s*TL$/i',
        '/^NAMA\s*TL$/i',
    ];

    private const OFF_CODES = ['L', 'OFF'];
    private const LEAVE_CODES = ['CUTI', 'CTD', 'CTSK'];
    private const INACTIVE_CODES = ['RESIGN'];

    public function __construct(private CutiRuleService $ruleService)
    {
    }

    public function normalizeLayananKey(?string $layanan): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string)$layanan)));
    }

    public function canonicalLayananAlias(?string $layanan): string
    {
        $norm = $this->normalizeLayananKey($layanan);
        if ($norm === '') {
            return '';
        }

        if (str_contains($norm, 'ichat') || str_contains($norm, 'myicon') || str_contains($norm, 'my icon')) {
            return 'cso_digilive_ichat';
        }
        if (str_contains($norm, 'digilive') && (str_contains($norm, 'dm') || str_contains($norm, 'social media') || str_contains($norm, 'wa'))) {
            return 'cso_digilive_dm';
        }
        if (str_contains($norm, 'backoffice') || str_contains($norm, 'back office')) {
            return 'cso_back_office';
        }

        return preg_replace('/[^a-z0-9]+/', '_', $norm);
    }

    public static function classifyShiftCode(?string $code): string
    {
        $c = strtoupper(trim((string)$code));
        if ($c === '') {
            return 'EMPTY';
        }
        if (in_array($c, self::OFF_CODES, true)) {
            return 'OFF';
        }
        if ($c === 'CTD') {
            return 'CTD';
        }
        if ($c === 'CTSK') {
            return 'CTSK';
        }
        if ($c === 'CUTI') {
            return 'CUTI';
        }
        if (in_array($c, self::INACTIVE_CODES, true)) {
            return 'RESIGN';
        }
        if (str_starts_with($c, 'TR')) {
            return 'TRAINING';
        }
        return 'SHIFT';
    }

    /**
     * Parse file jadwal final (.xlsx, .xls, .csv) menjadi struktur terdeteksi siap preview / simpan.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheet(
        string $filePath,
        string $ext,
        ?int $preferredYear = null,
        ?int $preferredMonth = null,
        bool $allowAutoDetectPeriod = true
    ): array {
        $ext = strtolower(trim($ext));

        if ($ext === 'csv' || $ext === 'txt') {
            $sheets = [['name' => 'CSV', 'rows' => $this->readCsvSheet($filePath)]];
        } else {
            $sheets = $this->readSpreadsheetSheets($filePath, $ext);
        }

        if (empty($sheets)) {
            throw new \InvalidArgumentException('Tidak ada sheet jadwal yang dapat dibaca dari file.');
        }

        // Cari semua kandidat baris jadwal dari sheet prioritas (GABUNGAN / sheet layanan)
        $parsedCandidates = [];
        $sourceSheetsUsed = [];
        $periodHistogram = [];

        foreach ($sheets as $sheet) {
            $res = $this->extractDateHeaderAndRows($sheet['rows'], $sheet['name']);
            if ($res === null) {
                continue;
            }
            $sourceSheetsUsed[] = $sheet['name'];
            foreach ($res['period_counts'] as $ymKey => $cnt) {
                $periodHistogram[$ymKey] = ($periodHistogram[$ymKey] ?? 0) + $cnt;
            }
            $parsedCandidates[] = $res;
        }

        if (empty($parsedCandidates)) {
            throw new \InvalidArgumentException(
                'Format kolom jadwal tidak terdeteksi. Pastikan file memiliki header NAMA, LAYANAN, dan kolom tanggal jadwal (seperti sheet GABUNGAN).'
            );
        }

        // Tentukan periode (tahun, bulan) target
        $detectedYear = null;
        $detectedMonth = null;
        if (!empty($periodHistogram)) {
            arsort($periodHistogram);
            $topYm = array_key_first($periodHistogram);
            if ($topYm && preg_match('/^(\d{4})-(\d{2})$/', (string)$topYm, $m)) {
                $detectedYear = (int)$m[1];
                $detectedMonth = (int)$m[2];
            }
        }

        $targetYear = $preferredYear;
        $targetMonth = $preferredMonth;

        if ($detectedYear !== null && $detectedMonth !== null) {
            $prefYm = ($preferredYear && $preferredMonth)
                ? sprintf('%04d-%02d', $preferredYear, $preferredMonth)
                : null;

            if ($prefYm && isset($periodHistogram[$prefYm])) {
                $targetYear = $preferredYear;
                $targetMonth = $preferredMonth;
            } elseif ($allowAutoDetectPeriod || !$prefYm) {
                $targetYear = $detectedYear;
                $targetMonth = $detectedMonth;
            } else {
                $detLabel = (self::MONTH_NAMES_ID[$detectedMonth] ?? $detectedMonth) . ' ' . $detectedYear;
                $reqLabel = (self::MONTH_NAMES_ID[$preferredMonth] ?? $preferredMonth) . ' ' . $preferredYear;
                throw new \InvalidArgumentException(
                    "File yang diunggah berisi jadwal periode {$detLabel}, tidak sesuai dengan periode dipilih ({$reqLabel})."
                );
            }
        } else {
            $nowWib = Carbon::now('Asia/Jakarta');
            $targetYear = $targetYear ?: (int)$nowWib->year;
            $targetMonth = $targetMonth ?: (int)$nowWib->month;
            $detectedYear = $targetYear;
            $detectedMonth = $targetMonth;
        }

        $daysInMonth = Carbon::createFromDate($targetYear, $targetMonth, 1)->daysInMonth;
        $targetYm = sprintf('%04d-%02d', $targetYear, $targetMonth);

        // Bangun daftar naker ter-normalisasi (deduplikasi bila membaca multi-sheet)
        $nakersByKey = [];
        $orderCounter = 0;

        foreach ($parsedCandidates as $cand) {
            $dayColMap = $cand['date_columns_by_ym'][$targetYm] ?? [];
            if (empty($dayColMap) && !empty($cand['plain_day_columns'])) {
                foreach ($cand['plain_day_columns'] as $cIdx => $dayNum) {
                    if ($dayNum >= 1 && $dayNum <= $daysInMonth) {
                        $dayColMap[$cIdx] = $dayNum;
                    }
                }
            }

            if (empty($dayColMap)) {
                continue;
            }

            foreach ($cand['raw_rows'] as $raw) {
                $rawDays = [];
                foreach ($dayColMap as $cIdx => $dayNum) {
                    $cellRaw = $raw['cells'][$cIdx] ?? null;
                    $code = $this->normalizeShiftCell($cellRaw);
                    if ($code !== '') {
                        $rawDays[(string)$dayNum] = $code;
                    }
                }

                $stats = $this->recomputeRowShiftStats($rawDays);
                $days = $stats['days'];
                $shiftSummary = $stats['shift_summary'];
                $workingDays = $stats['total_hari_kerja'];

                if (empty($days) && $raw['layanan'] === '') {
                    continue;
                }

                $normNama = $this->ruleService->normalizeName($raw['nama']);
                if ($normNama === '') {
                    continue;
                }

                $layanan = $raw['layanan'] !== ''
                    ? $raw['layanan']
                    : $this->inferLayananFromSheetName($cand['sheet_name']);

                $entry = [
                    'row_order'        => $raw['no'] ?: (++$orderCounter),
                    'nama'             => $raw['nama'],
                    'norm_nama'        => $normNama,
                    'email_corpo'      => $raw['email_corpo'] ?: null,
                    'nip'              => $raw['nip'] ?: null,
                    'username_sip'     => $raw['username_sip'] ?: $this->ruleService->resolveUsernameSip(null, $raw['nama']),
                    'finger_id'        => $raw['finger_id'] ?: null,
                    'gender'           => $raw['gender'] ?: null,
                    'level'            => $raw['level'] ?: $this->ruleService->resolveLevel($layanan),
                    'layanan'          => $layanan,
                    'norm_layanan'     => $this->normalizeLayananKey($layanan),
                    'team_leader'      => $raw['team_leader'] ?: null,
                    'days'             => $days,
                    'shift_summary'    => $shiftSummary,
                    'total_hari_kerja' => $workingDays,
                    'total_hari'       => count($days),
                    'kesesuaian'       => $raw['kesesuaian'] ?: null,
                ];

                if (!isset($nakersByKey[$normNama])) {
                    $nakersByKey[$normNama] = $entry;
                } else {
                    // Merge extra days if any
                    $existing = $nakersByKey[$normNama];
                    $existing['days'] = $existing['days'] + $entry['days'];
                    ksort($existing['days'], SORT_NUMERIC);
                    $nakersByKey[$normNama] = $existing;
                }
            }
        }

        $nakers = array_values($nakersByKey);
        if (empty($nakers)) {
            throw new \InvalidArgumentException(
                'Tidak ditemukan baris jadwal naker yang valid untuk periode '
                . (self::MONTH_NAMES_ID[$targetMonth] ?? $targetMonth) . " {$targetYear}."
            );
        }

        // Hitung agregasi layanan & shift global
        $layananCounts = [];
        $globalShiftSummary = [];
        $totalCells = 0;

        foreach ($nakers as &$nk) {
            $lay = $nk['layanan'] ?: 'Tanpa Layanan';
            $layananCounts[$lay] = ($layananCounts[$lay] ?? 0) + 1;
            $totalCells += count($nk['days']);
            foreach ($nk['shift_summary'] as $code => $cnt) {
                $globalShiftSummary[$code] = ($globalShiftSummary[$code] ?? 0) + $cnt;
            }
        }
        unset($nk);

        ksort($layananCounts);
        arsort($globalShiftSummary);

        $layanansBreakdown = [];
        foreach ($layananCounts as $layName => $cnt) {
            $layanansBreakdown[] = [
                'layanan' => $layName,
                'count'   => $cnt,
            ];
        }

        $distinctLayanans = array_keys($layananCounts);
        $isCombined = count($distinctLayanans) > 1
            || in_array('GABUNGAN', array_map('strtoupper', $sourceSheetsUsed), true);
        $detectedLayanan = count($distinctLayanans) === 1
            ? $distinctLayanans[0]
            : 'ALL LAYANAN';

        $calendar = $this->buildMonthCalendarAndWeeks($targetYear, $targetMonth);
        $monthLabel = (self::MONTH_NAMES_ID[$targetMonth] ?? (string)$targetMonth) . ' ' . $targetYear;

        return [
            'tahun'               => $targetYear,
            'bulan'               => $targetMonth,
            'month_name'          => $monthLabel,
            'detected_year'       => $detectedYear,
            'detected_month'      => $detectedMonth,
            'detected_layanan'    => $detectedLayanan,
            'is_combined'         => $isCombined,
            'source_sheet'        => implode(', ', $sourceSheetsUsed),
            'days_in_month'       => $daysInMonth,
            'dates'               => $calendar['dates'],
            'weeks'               => $calendar['weeks'],
            'default_week_index'  => $calendar['default_week_index'],
            'nakers_count'        => count($nakers),
            'entries_count'       => $totalCells,
            'layanans_count'      => count($distinctLayanans),
            'layanans'            => $distinctLayanans,
            'layanans_breakdown'  => $layanansBreakdown,
            'shift_summary'       => $globalShiftSummary,
            'nakers'              => $nakers,
        ];
    }

    /**
     * Analisa perubahan naker (pindah layanan, resign/eliminasi, baru, selisih dengan Acuan Data Naker)
     * menggunakan Master User/Kuota (hasil Upload Data Naker) & Jadwal Final periode sebelumnya.
     *
     * @return array<string, mixed>
     */
    public function analyzeAndSyncScheduleChanges(
        array &$parsed,
        bool $persistChanges = false,
        ?User $actor = null,
        ?CutiFinalSchedule $scheduleRecord = null
    ): array {
        $targetYear = (int)($parsed['tahun'] ?? 0);
        $targetMonth = (int)($parsed['bulan'] ?? 0);
        $curLabel = $this->ruleService->formatMonthYearLabel($targetYear, $targetMonth);
        $nextLabel = $this->ruleService->formatNextMonthLabel($targetYear, $targetMonth);
        $actorName = $actor?->name ?: 'Desk Control';

        $users = User::with('roles')->get();
        $userByNormName = [];
        $userByEmail = [];
        $userBySip = [];
        foreach ($users as $u) {
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $userByNormName[$norm] = $u;
            }
            $emailLower = strtolower(trim((string)$u->email));
            if ($emailLower !== '') {
                $userByEmail[$emailLower] = $u;
                $local = trim(explode('@', $emailLower)[0]);
                if ($local !== '') {
                    $userBySip[$local] = $u;
                }
            }
        }

        $kuotaByNorm = [];
        $kuotaByUserId = [];
        $kuotas = CutiKuota::where('tahun', $targetYear)
            ->orWhere('tahun', $targetYear - 1)
            ->orderByDesc('tahun')
            ->get();
        foreach ($kuotas as $k) {
            if ($k->user_id && !isset($kuotaByUserId[$k->user_id])) {
                $kuotaByUserId[$k->user_id] = $k;
            }
            $kn = $this->ruleService->normalizeName($k->nama);
            if ($kn !== '' && !isset($kuotaByNorm[$kn])) {
                $kuotaByNorm[$kn] = $k;
            }
        }

        // Ambil entri jadwal terbaru sebelumnya (periode < target ATAU upload sebelumnya pada periode yg sama) per naker
        $targetYm = $targetYear * 12 + $targetMonth;
        $prevEntries = CutiFinalScheduleEntry::query()
            ->whereRaw('(tahun * 12 + bulan) <= ?', [$targetYm])
            ->when($scheduleRecord?->id, fn ($q) => $q->where('final_schedule_id', '!=', $scheduleRecord->id))
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('final_schedule_id')
            ->get();

        $prevEntryByNorm = [];
        $prevEntryByUserId = [];
        foreach ($prevEntries as $pe) {
            if (($pe->tahun * 12 + $pe->bulan) === $targetYm && $pe->final_schedule_id === ($scheduleRecord?->id)) {
                continue;
            }
            if ($pe->user_id && !isset($prevEntryByUserId[$pe->user_id])) {
                $prevEntryByUserId[$pe->user_id] = $pe;
            }
            if (!empty($pe->norm_nama) && !isset($prevEntryByNorm[$pe->norm_nama])) {
                $prevEntryByNorm[$pe->norm_nama] = $pe;
            }
        }

        $activeNakers = [];
        $eliminatedResignNakers = [];
        $mutatedNakers = [];
        $resignMarkedNakers = [];
        $acuanMismatches = [];
        $baruCount = 0;
        $layananChangedCount = 0;
        $resignCount = 0;
        $matchedActiveUserIds = [];

        foreach ($parsed['nakers'] as $nk) {
            $norm = $nk['norm_nama'];
            $emailLower = strtolower(trim((string)($nk['email_corpo'] ?? '')));
            $sipLower = strtolower(trim((string)($nk['username_sip'] ?? '')));

            /** @var ?User $matchedUser */
            $matchedUser = $userByNormName[$norm]
                ?? ($emailLower !== '' ? ($userByEmail[$emailLower] ?? null) : null)
                ?? ($sipLower !== '' ? ($userBySip[$sipLower] ?? null) : null);

            /** @var ?CutiKuota $matchedKuota */
            $matchedKuota = ($matchedUser ? ($kuotaByUserId[$matchedUser->id] ?? null) : null)
                ?? ($kuotaByNorm[$norm] ?? null);

            /** @var ?CutiFinalScheduleEntry $prevEntry */
            $prevEntry = ($matchedUser ? ($prevEntryByUserId[$matchedUser->id] ?? null) : null)
                ?? ($prevEntryByNorm[$norm] ?? null);

            $resYear = $matchedUser?->resigned_year ?: $matchedKuota?->resigned_year ?: ($prevEntry?->is_resigned ? $prevEntry->tahun : null);
            $resMonth = $matchedUser?->resigned_month ?: $matchedKuota?->resigned_month ?: ($prevEntry?->is_resigned ? $prevEntry->bulan : null);

            $hasResignCodeInFile = in_array('RESIGN', array_values((array)($nk['days'] ?? [])), true)
                || strtoupper(trim((string)($nk['layanan'] ?? ''))) === 'RESIGN';
            $isPreviouslyEliminated = $this->ruleService->isPeriodAfterResign($targetYear, $targetMonth, $resYear, $resMonth);

            // Jika naker sudah tertanda RESIGN di bulan sebelumnya -> tereliminasi otomatis pada bulan berikutnya
            if ($isPreviouslyEliminated) {
                $eliminatedResignNakers[] = [
                    'nama'            => $nk['nama'],
                    'layanan'         => $nk['layanan'] ?: ($matchedUser?->jabatan ?: '-'),
                    'resigned_period' => $this->ruleService->formatMonthYearLabel((int)$resYear, (int)$resMonth),
                    'effective_from'  => $this->ruleService->formatNextMonthLabel((int)$resYear, (int)$resMonth),
                ];
                continue;
            }

            if ($matchedUser) {
                $matchedActiveUserIds[$matchedUser->id] = true;
            }

            $newSchedLayanan = trim((string)($nk['layanan'] ?? ''));
            $masterLayanan = trim((string)($matchedUser?->jabatan ?: $matchedKuota?->layanan ?: ''));
            $prevSchedLayanan = ($prevEntry && (($prevEntry->tahun * 12 + $prevEntry->bulan) < $targetYm))
                ? trim((string)$prevEntry->layanan)
                : '';

            $changeStatus = 'tetap';
            $prevLayananOut = null;
            $changeNotes = null;
            $acuanMismatch = false;
            $isResignedNow = $hasResignCodeInFile;

            if ($isResignedNow) {
                $resignCount++;
                $changeStatus = 'resign';
                $changeNotes = "Tertanda RESIGN di {$curLabel}; tereliminasi otomatis mulai {$nextLabel}.";
                $resignMarkedNakers[] = [
                    'nama'           => $nk['nama'],
                    'layanan'        => $newSchedLayanan ?: ($masterLayanan ?: '-'),
                    'effective_from' => $nextLabel,
                ];

                if ($persistChanges) {
                    $this->ruleService->markNakerResigned(
                        $matchedUser,
                        $nk['nama'],
                        $targetYear,
                        $targetMonth,
                        'jadwal_final',
                        $scheduleRecord?->id,
                        $actorName,
                        $changeNotes
                    );
                }
            } elseif (!$matchedUser && !$matchedKuota && !$prevEntry) {
                $baruCount++;
                $changeStatus = 'baru';
                $changeNotes = "Naker baru terjadwal di {$curLabel} ({$newSchedLayanan}).";
                $mutatedNakers[] = [
                    'nama'          => $nk['nama'],
                    'prev_layanan'  => null,
                    'to_layanan'    => $newSchedLayanan,
                    'change_status' => 'baru',
                    'change_notes'  => $changeNotes,
                ];
            } else {
                $prevLayananChanged = $prevSchedLayanan !== ''
                    && $newSchedLayanan !== ''
                    && $this->normalizeLayananKey($prevSchedLayanan) !== $this->normalizeLayananKey($newSchedLayanan);

                $masterDiffersFromSched = $masterLayanan !== ''
                    && $newSchedLayanan !== ''
                    && $this->normalizeLayananKey($masterLayanan) !== $this->normalizeLayananKey($newSchedLayanan)
                    && $this->canonicalLayananAlias($masterLayanan) !== $this->canonicalLayananAlias($newSchedLayanan);

                // Deteksi apakah Acuan Data Naker diubah belakangan daripada jadwal sebelumnya
                if ($prevLayananChanged) {
                    $layananChangedCount++;
                    $changeStatus = 'pindah_layanan';
                    $prevLayananOut = $prevSchedLayanan;
                    $changeNotes = "Pindah layanan dari {$prevSchedLayanan} → {$newSchedLayanan}";
                    $mutatedNakers[] = [
                        'nama'          => $nk['nama'],
                        'prev_layanan'  => $prevSchedLayanan,
                        'to_layanan'    => $newSchedLayanan,
                        'change_status' => 'pindah_layanan',
                        'change_notes'  => $changeNotes,
                    ];

                    if ($masterDiffersFromSched) {
                        $acuanMismatch = true;
                        $acuanMismatches[] = [
                            'nama'             => $nk['nama'],
                            'acuan_layanan'    => $masterLayanan,
                            'schedule_layanan' => $newSchedLayanan,
                        ];
                    }
                } elseif ($masterDiffersFromSched) {
                    $layananChangedCount++;
                    $changeStatus = 'pindah_layanan';
                    $prevLayananOut = $masterLayanan;
                    $changeNotes = "Mutasi layanan (Acuan Data Naker: {$masterLayanan} → Jadwal: {$newSchedLayanan})";
                    $acuanMismatch = true;
                    $acuanMismatches[] = [
                        'nama'             => $nk['nama'],
                        'acuan_layanan'    => $masterLayanan,
                        'schedule_layanan' => $newSchedLayanan,
                    ];
                    $mutatedNakers[] = [
                        'nama'          => $nk['nama'],
                        'prev_layanan'  => $masterLayanan,
                        'to_layanan'    => $newSchedLayanan,
                        'change_status' => 'pindah_layanan',
                        'change_notes'  => $changeNotes,
                    ];
                }

                // Sinkronkan perpindahan layanan & TL ke User/Kuota + ploting_history saat upload Jadwal Final
                // tanpa mengubah kredensial login (email/password), link eskalasi, atau template
                if ($persistChanges && $matchedUser && $newSchedLayanan !== '') {
                    $oldJab = trim((string)$matchedUser->jabatan);
                    $oldRole = $matchedUser->roles->first()?->name ?? 'Agent';
                    $oldTl = trim((string)$matchedUser->team_leader);
                    $newTl = trim((string)($nk['team_leader'] ?? ''));

                    $jabChanged = $oldJab === '' || $this->normalizeLayananKey($oldJab) !== $this->normalizeLayananKey($newSchedLayanan);
                    $tlChanged = $newTl !== '' && strcasecmp($oldTl, $newTl) !== 0;

                    if ($jabChanged) {
                        $matchedUser->jabatan = $newSchedLayanan;
                    }
                    if ($tlChanged) {
                        $matchedUser->team_leader = $newTl;
                    }

                    $newRole = $oldRole;
                    if ($jabChanged && $oldRole !== 'Admin' && $oldRole !== 'SPV') {
                        $inferredRole = $this->ruleService->resolveRoleFromLayanan($newSchedLayanan);
                        if ($inferredRole !== $oldRole) {
                            \Spatie\Permission\Models\Role::firstOrCreate(['name' => $inferredRole, 'guard_name' => 'sanctum']);
                            $matchedUser->syncRoles([$inferredRole]);
                            $newRole = $inferredRole;
                        }
                    }

                    if ($jabChanged || $newRole !== $oldRole) {
                        $evType = ($jabChanged && $newRole !== $oldRole)
                            ? 'role_and_layanan_changed'
                            : ($jabChanged ? ($oldJab !== '' ? 'layanan_changed' : 'baru') : 'role_changed');
                        $this->ruleService->appendUserPlotingHistory($matchedUser, [
                            'event_type'   => $evType,
                            'source'       => 'jadwal_final',
                            'from_jabatan' => $oldJab !== '' ? $oldJab : null,
                            'to_jabatan'   => $newSchedLayanan,
                            'from_role'    => $oldRole,
                            'to_role'      => $newRole,
                            'from_tl'      => $oldTl !== '' ? $oldTl : null,
                            'to_tl'        => $newTl !== '' ? $newTl : ($oldTl !== '' ? $oldTl : null),
                            'period_label' => $curLabel,
                            'schedule_id'  => $scheduleRecord?->id,
                            'notes'        => $oldJab !== ''
                                ? "Perubahan layanan {$oldJab} → {$newSchedLayanan} pada Jadwal Final {$curLabel}"
                                : "Terjadwal pada {$newSchedLayanan} ({$curLabel})",
                            'changed_by'   => $actorName,
                        ], false);
                    }

                    if ($jabChanged || $tlChanged) {
                        $matchedUser->save();
                    }

                    if ($matchedKuota && $jabChanged) {
                        CutiKuota::where('user_id', $matchedUser->id)
                            ->where('tahun', '>=', $targetYear)
                            ->update([
                                'layanan'     => $newSchedLayanan,
                                'team_leader' => $newTl !== '' ? $newTl : $matchedKuota->team_leader,
                            ]);
                    }
                }
            }

            $nk['is_resigned'] = $isResignedNow;
            $nk['prev_layanan'] = $prevLayananOut;
            $nk['change_status'] = $changeStatus;
            $nk['change_notes'] = $changeNotes;
            $nk['acuan_layanan'] = $masterLayanan ?: null;
            $nk['acuan_mismatch'] = $acuanMismatch;
            $activeNakers[] = $nk;
        }

        // Deteksi naker aktif dari Acuan Data Naker yang tidak ada di file ALL LAYANAN
        $missingActiveFromSchedule = [];
        if (!empty($parsed['is_combined'])) {
            foreach ($users as $u) {
                $isNaker = $this->ruleService->isOperationalNakerUser($u);
                if (!$isNaker) {
                    continue;
                }
                if ($this->ruleService->isPeriodAfterResign($targetYear, $targetMonth, $u->resigned_year, $u->resigned_month)) {
                    continue;
                }
                if (!isset($matchedActiveUserIds[$u->id])) {
                    $missingActiveFromSchedule[] = [
                        'nama'    => $u->name,
                        'layanan' => $u->jabatan ?: '-',
                    ];
                }
            }
        }

        $parsed['nakers'] = $activeNakers;
        $this->recomputeParsedTotals($parsed);

        $changeSummary = [
            'layanan_changed_count'     => $layananChangedCount,
            'baru_count'                => $baruCount,
            'resign_count'              => $resignCount,
            'eliminated_resign_count'   => count($eliminatedResignNakers),
            'acuan_mismatch_count'      => count($acuanMismatches),
            'missing_schedule_count'    => count($missingActiveFromSchedule),
            'eliminated_resign_nakers'  => array_slice($eliminatedResignNakers, 0, 50),
            'resign_marked_nakers'      => array_slice($resignMarkedNakers, 0, 50),
            'mutated_nakers'            => array_slice($mutatedNakers, 0, 50),
            'acuan_mismatches'          => array_slice($acuanMismatches, 0, 30),
            'missing_from_schedule'     => array_slice($missingActiveFromSchedule, 0, 30),
        ];
        $parsed['change_summary'] = $changeSummary;

        return $changeSummary;
    }

    /**
     * Hitung ulang metrik agregat parsed schedule setelah filtering/eliminasi naker resign.
     */
    private function recomputeParsedTotals(array &$parsed): void
    {
        $layananCounts = [];
        $globalShiftSummary = [];
        $totalCells = 0;

        foreach ($parsed['nakers'] as $nk) {
            $lay = $nk['layanan'] ?: 'Tanpa Layanan';
            $layananCounts[$lay] = ($layananCounts[$lay] ?? 0) + 1;
            $totalCells += count((array)($nk['days'] ?? []));
            foreach ((array)($nk['shift_summary'] ?? []) as $code => $cnt) {
                $globalShiftSummary[$code] = ($globalShiftSummary[$code] ?? 0) + $cnt;
            }
        }

        ksort($layananCounts);
        arsort($globalShiftSummary);

        $layanansBreakdown = [];
        foreach ($layananCounts as $layName => $cnt) {
            $layanansBreakdown[] = [
                'layanan' => $layName,
                'count'   => $cnt,
            ];
        }

        $distinctLayanans = array_keys($layananCounts);
        $parsed['nakers_count'] = count($parsed['nakers']);
        $parsed['entries_count'] = $totalCells;
        $parsed['layanans_count'] = count($distinctLayanans);
        $parsed['layanans'] = $distinctLayanans;
        $parsed['layanans_breakdown'] = $layanansBreakdown;
        $parsed['shift_summary'] = $globalShiftSummary;
    }

    /**
     * Simpan baris-baris jadwal final hasil parse ke tabel cuti_final_schedule_entries.
     */
    public function persistParsedEntries(CutiFinalSchedule $schedule, array $parsed): void
    {
        $users = User::all(['id', 'name', 'email']);
        $userByNormName = [];
        $userByEmail = [];
        $userBySip = [];

        foreach ($users as $u) {
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $userByNormName[$norm] = $u->id;
            }
            $emailLower = strtolower(trim((string)$u->email));
            if ($emailLower !== '') {
                $userByEmail[$emailLower] = $u->id;
                $local = trim(explode('@', $emailLower)[0]);
                if ($local !== '') {
                    $userBySip[$local] = $u->id;
                }
            }
        }

        $now = now()->toDateTimeString();
        $rowsToInsert = [];

        foreach ($parsed['nakers'] as $idx => $nk) {
            $norm = $nk['norm_nama'];
            $emailLower = strtolower(trim((string)($nk['email_corpo'] ?? '')));
            $sipLower = strtolower(trim((string)($nk['username_sip'] ?? '')));

            $matchedUserId = $userByNormName[$norm]
                ?? ($emailLower !== '' ? ($userByEmail[$emailLower] ?? null) : null)
                ?? ($sipLower !== '' ? ($userBySip[$sipLower] ?? null) : null);

            $rowsToInsert[] = [
                'final_schedule_id' => $schedule->id,
                'user_id'           => $matchedUserId,
                'tahun'             => $parsed['tahun'],
                'bulan'             => $parsed['bulan'],
                'row_order'         => $nk['row_order'] ?: ($idx + 1),
                'nama'              => $nk['nama'],
                'norm_nama'         => $norm,
                'email_corpo'       => $nk['email_corpo'],
                'nip'               => $nk['nip'],
                'username_sip'      => $nk['username_sip'],
                'finger_id'         => $nk['finger_id'],
                'gender'            => $nk['gender'],
                'level'             => $nk['level'],
                'layanan'           => $nk['layanan'],
                'norm_layanan'      => $nk['norm_layanan'],
                'team_leader'       => $nk['team_leader'],
                'days'              => json_encode($nk['days'], JSON_UNESCAPED_UNICODE),
                'shift_summary'     => json_encode($nk['shift_summary'], JSON_UNESCAPED_UNICODE),
                'total_hari_kerja'  => $nk['total_hari_kerja'],
                'total_hari'        => $nk['total_hari'],
                'kesesuaian'        => $nk['kesesuaian'],
                'is_resigned'       => (bool)($nk['is_resigned'] ?? false),
                'prev_layanan'      => $nk['prev_layanan'] ?? null,
                'change_status'     => $nk['change_status'] ?? 'tetap',
                'change_notes'      => $nk['change_notes'] ?? null,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rowsToInsert, 100) as $chunk) {
            CutiFinalScheduleEntry::insert($chunk);
        }
    }

    /**
     * Resolusi entri jadwal final aktif untuk (tahun, bulan) dengan mempertimbangkan upload gabungan & revisi layanan terbaru.
     *
     * @return array{schedule: ?CutiFinalSchedule, entries: Collection<int, CutiFinalScheduleEntry>}
     */
    public function resolveActiveScheduleEntries(int $tahun, int $bulan, ?int $specificScheduleId = null): array
    {
        if ($specificScheduleId !== null) {
            $schedule = CutiFinalSchedule::with('uploader:id,name,email,jabatan')
                ->find($specificScheduleId);
            if (!$schedule) {
                return ['schedule' => null, 'entries' => collect()];
            }
            $entries = CutiFinalScheduleEntry::where('final_schedule_id', $schedule->id)
                ->orderBy('row_order')
                ->orderBy('nama')
                ->get();
            return ['schedule' => $schedule, 'entries' => $entries];
        }

        $schedules = CutiFinalSchedule::with('uploader:id,name,email,jabatan')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where('imported_nakers_count', '>', 0)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        if ($schedules->isEmpty()) {
            return ['schedule' => null, 'entries' => collect()];
        }

        $latestAll = $schedules->first(function (CutiFinalSchedule $s) {
            $lay = strtoupper(trim((string)$s->layanan));
            return $lay === '' || $lay === 'ALL LAYANAN' || count((array)$s->imported_layanans) > 1;
        });

        $effectiveSchedules = collect();
        foreach ($schedules as $s) {
            if ($latestAll && $s->id === $latestAll->id) {
                $effectiveSchedules->push($s);
                break; // Schedule ALL LAYANAN ini menggantikan upload lebih lama
            }
            $effectiveSchedules->push($s);
        }

        // Ambil entri terbaru per layanan dari effectiveSchedules (newest-first)
        $mergedByLayanan = [];
        $entriesBySchedule = CutiFinalScheduleEntry::whereIn('final_schedule_id', $effectiveSchedules->pluck('id'))
            ->orderBy('row_order')
            ->orderBy('nama')
            ->get()
            ->groupBy('final_schedule_id');

        foreach ($effectiveSchedules as $sched) {
            $schedEntries = $entriesBySchedule->get($sched->id, collect());
            $groupedByLay = $schedEntries->groupBy('norm_layanan');
            foreach ($groupedByLay as $normLay => $rows) {
                if (!isset($mergedByLayanan[$normLay])) {
                    $mergedByLayanan[$normLay] = $rows;
                }
            }
        }

        $resignedUsers = User::whereNotNull('resigned_year')
            ->whereNotNull('resigned_month')
            ->get(['id', 'name', 'resigned_year', 'resigned_month']);
        $resignedByUserId = [];
        $resignedByNorm = [];
        foreach ($resignedUsers as $ru) {
            if ($this->ruleService->isPeriodAfterResign($tahun, $bulan, $ru->resigned_year, $ru->resigned_month)) {
                $resignedByUserId[$ru->id] = true;
                $rn = $this->ruleService->normalizeName($ru->name);
                if ($rn !== '') {
                    $resignedByNorm[$rn] = true;
                }
            }
        }

        $allEntries = collect();
        foreach ($mergedByLayanan as $rows) {
            foreach ($rows as $r) {
                $isEliminated = ($r->user_id && isset($resignedByUserId[$r->user_id]))
                    || (!empty($r->norm_nama) && isset($resignedByNorm[$r->norm_nama]));
                if ($isEliminated) {
                    continue;
                }
                $allEntries->push($r);
            }
        }

        return [
            'schedule' => $schedules->first(),
            'entries'  => $allEntries,
        ];
    }

    /**
     * Resolusi layanan target milik user (Agent/TS) pada kumpulan entri jadwal final.
     */
    public function resolveUserMatchedLayanan(User $user, Collection $entries): array
    {
        $normName = $this->ruleService->normalizeName($user->name);
        $emailLower = strtolower(trim((string)$user->email));
        $accountLocal = $emailLower !== '' ? trim(explode('@', $emailLower)[0]) : '';

        // 1. Cocokkan langsung baris user di dalam jadwal final
        $selfEntry = $entries->first(function (CutiFinalScheduleEntry $e) use ($user, $normName, $accountLocal) {
            if ($e->user_id && (int)$e->user_id === (int)$user->id) {
                return true;
            }
            if ($normName !== '' && $e->norm_nama === $normName) {
                return true;
            }
            if ($accountLocal !== '' && strtolower(trim((string)$e->username_sip)) === $accountLocal) {
                return true;
            }
            return false;
        });

        if ($selfEntry) {
            return [
                'norm_layanan' => $selfEntry->norm_layanan,
                'layanan'      => $selfEntry->layanan,
                'self_entry'   => $selfEntry,
            ];
        }

        // 2. Fallback dari jabatan User atau CutiKuota
        $rawJab = trim((string)$user->jabatan);
        if ($rawJab === '') {
            $kuota = CutiKuota::where('user_id', $user->id)
                ->orWhere('nama', $user->name)
                ->orderByDesc('tahun')
                ->first();
            $rawJab = trim((string)($kuota?->layanan ?? ''));
        }

        if ($rawJab === '') {
            return [
                'norm_layanan' => null,
                'layanan'      => '',
                'self_entry'   => null,
            ];
        }

        $targetNorm = $this->normalizeLayananKey($rawJab);
        $directMatch = $entries->first(fn(CutiFinalScheduleEntry $e) => $e->norm_layanan === $targetNorm);
        if ($directMatch) {
            return [
                'norm_layanan' => $directMatch->norm_layanan,
                'layanan'      => $directMatch->layanan,
                'self_entry'   => null,
            ];
        }

        $targetAlias = $this->canonicalLayananAlias($rawJab);
        $aliasMatch = $entries->first(fn(CutiFinalScheduleEntry $e) => $this->canonicalLayananAlias($e->layanan) === $targetAlias);
        if ($aliasMatch) {
            return [
                'norm_layanan' => $aliasMatch->norm_layanan,
                'layanan'      => $aliasMatch->layanan,
                'self_entry'   => null,
            ];
        }

        return [
            'norm_layanan' => $targetNorm,
            'layanan'      => $rawJab,
            'self_entry'   => null,
        ];
    }

    /**
     * Hitung ulang ringkasan kode shift dan total hari kerja pada baris jadwal final.
     *
     * @param array<int|string, string> $days
     * @return array{days: array<string, string>, shift_summary: array<string, int>, total_hari_kerja: int, total_hari: int}
     */
    public function recomputeRowShiftStats(array $days): array
    {
        $cleanDays = [];
        $shiftSummary = [];
        $workingDays = 0;

        foreach ($days as $dayNum => $rawCode) {
            $num = (int)$dayNum;
            $code = strtoupper(trim((string)$rawCode));
            if ($num <= 0 || $code === '') {
                continue;
            }
            $dKey = (string)$num;
            $cleanDays[$dKey] = $code;
            $shiftSummary[$code] = ($shiftSummary[$code] ?? 0) + 1;

            $cat = self::classifyShiftCode($code);
            if ($cat === 'SHIFT' || $cat === 'TRAINING') {
                $workingDays++;
            }
        }
        ksort($cleanDays, SORT_NUMERIC);

        return [
            'days'             => $cleanDays,
            'shift_summary'    => $shiftSummary,
            'total_hari_kerja' => $workingDays,
            'total_hari'       => count($cleanDays),
        ];
    }

    /**
     * Cocokkan entri jadwal final milik seorang naker berdasarkan user_id, nama ternormalisasi, atau SIP.
     */
    private function findMatchingScheduleEntriesForNaker(Collection $entries, string $nama, ?int $userId = null): Collection
    {
        $normNama = $this->ruleService->normalizeName($nama);
        $user = $userId ? User::find($userId) : $this->ruleService->resolveMatchedUser($nama);
        $accountLocal = ($user && !empty($user->email))
            ? strtolower(trim(explode('@', (string)$user->email)[0] ?? ''))
            : '';

        return $entries->filter(function (CutiFinalScheduleEntry $e) use ($userId, $user, $normNama, $accountLocal) {
            $effectiveUserId = $userId ?: $user?->id;
            if ($effectiveUserId && $e->user_id && (int)$e->user_id === (int)$effectiveUserId) {
                return true;
            }
            if ($normNama !== '' && $e->norm_nama === $normNama) {
                return true;
            }
            if ($accountLocal !== '' && strtolower(trim((string)$e->username_sip)) === $accountLocal) {
                return true;
            }
            return false;
        })->values();
    }

    /**
     * Terapkan perubahan kode shift (mis. CTD insidental) langsung ke Jadwal Final Bulanan terunggah.
     *
     * @return array{updated: bool, previous_code: string|null, schedule_id: int|null, schedule_title: string|null}
     */
    public function applyShiftCodeOverrideForNaker(
        string $nama,
        ?int $userId,
        string $tanggal,
        string $newCode = 'CTD'
    ): array {
        $dt = Carbon::parse($tanggal);
        $year = (int)$dt->year;
        $month = (int)$dt->month;
        $dayKey = (string)((int)$dt->day);
        $code = strtoupper(trim($newCode));

        $resolved = $this->resolveActiveScheduleEntries($year, $month);
        $entries = $resolved['entries'] ?? collect();
        if ($entries->isEmpty()) {
            return [
                'updated'        => false,
                'previous_code'  => null,
                'schedule_id'    => null,
                'schedule_title' => null,
            ];
        }

        $matched = $this->findMatchingScheduleEntriesForNaker($entries, $nama, $userId);
        if ($matched->isEmpty()) {
            return [
                'updated'        => false,
                'previous_code'  => null,
                'schedule_id'    => null,
                'schedule_title' => $resolved['schedule']?->title,
            ];
        }

        $previousCode = null;
        $scheduleId = null;
        foreach ($matched as $entry) {
            $days = is_array($entry->days) ? $entry->days : [];
            if ($previousCode === null) {
                $rawPrev = $days[$dayKey] ?? ($days[(int)$dayKey] ?? null);
                $previousCode = $rawPrev !== null ? strtoupper(trim((string)$rawPrev)) : null;
            }
            unset($days[(int)$dayKey]);
            $days[$dayKey] = $code;

            $stats = $this->recomputeRowShiftStats($days);
            $entry->days = $stats['days'];
            $entry->shift_summary = $stats['shift_summary'];
            $entry->total_hari_kerja = $stats['total_hari_kerja'];
            $entry->total_hari = $stats['total_hari'];
            $entry->save();
            $scheduleId = (int)$entry->final_schedule_id;
        }

        return [
            'updated'        => true,
            'previous_code'  => $previousCode,
            'schedule_id'    => $scheduleId,
            'schedule_title' => $resolved['schedule']?->title,
        ];
    }

    /**
     * Kembalikan kode shift semula pada Jadwal Bulanan ketika pencatatan CTD dibatalkan.
     */
    public function revertCtdOnFinalScheduleEntries(
        string $nama,
        ?int $userId,
        string $tanggal,
        ?string $previousCode = null
    ): bool {
        $dt = Carbon::parse($tanggal);
        $year = (int)$dt->year;
        $month = (int)$dt->month;
        $dayKey = (string)((int)$dt->day);

        $resolved = $this->resolveActiveScheduleEntries($year, $month);
        $entries = $resolved['entries'] ?? collect();
        if ($entries->isEmpty()) {
            return false;
        }

        $matched = $this->findMatchingScheduleEntriesForNaker($entries, $nama, $userId);
        if ($matched->isEmpty()) {
            return false;
        }

        $revertedAny = false;
        $prevClean = strtoupper(trim((string)$previousCode));
        foreach ($matched as $entry) {
            $days = is_array($entry->days) ? $entry->days : [];
            $curCode = strtoupper(trim((string)($days[$dayKey] ?? ($days[(int)$dayKey] ?? ''))));
            if ($curCode !== 'CTD') {
                continue;
            }

            unset($days[(int)$dayKey], $days[$dayKey]);
            if ($prevClean !== '' && $prevClean !== 'CTD') {
                $days[$dayKey] = $prevClean;
            }

            $stats = $this->recomputeRowShiftStats($days);
            $entry->days = $stats['days'];
            $entry->shift_summary = $stats['shift_summary'];
            $entry->total_hari_kerja = $stats['total_hari_kerja'];
            $entry->total_hari = $stats['total_hari'];
            $entry->save();
            $revertedAny = true;
        }

        return $revertedAny;
    }

    /**
     * Pastikan CTD insidental aktif pada bulan/tahun target juga tampil di entri Jadwal Bulanan meskipun upload dilakukan belakangan.
     */
    public function overlayActiveCtdOntoEntries(Collection $entries, int $year, int $month): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth()->format('Y-m-d');
        $dtEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth()->format('Y-m-d');

        $ctdRows = CutiRequest::where('request_type', 'CTD')
            ->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->whereDate('start_date', '<=', $dtEnd)
            ->whereDate('end_date', '>=', $dtStart)
            ->get();

        if ($ctdRows->isEmpty()) {
            return;
        }

        foreach ($ctdRows as $ctdReq) {
            $matched = $this->findMatchingScheduleEntriesForNaker($entries, (string)$ctdReq->nama, $ctdReq->user_id);
            if ($matched->isEmpty()) {
                continue;
            }

            $dates = !empty($ctdReq->dates_approved)
                ? (array)$ctdReq->dates_approved
                : (!empty($ctdReq->dates_requested) ? (array)$ctdReq->dates_requested : [$ctdReq->start_date?->format('Y-m-d')]);

            foreach ($dates as $dStr) {
                if (!$dStr) continue;
                $dt = Carbon::parse($dStr);
                if ((int)$dt->year !== $year || (int)$dt->month !== $month) {
                    continue;
                }
                $dayKey = (string)((int)$dt->day);
                foreach ($matched as $entry) {
                    $days = is_array($entry->days) ? $entry->days : [];
                    unset($days[(int)$dayKey]);
                    $days[$dayKey] = 'CTD';
                    $stats = $this->recomputeRowShiftStats($days);
                    $entry->days = $stats['days'];
                    $entry->shift_summary = $stats['shift_summary'];
                    $entry->total_hari_kerja = $stats['total_hari_kerja'];
                    $entry->total_hari = $stats['total_hari'];
                }
            }
        }
    }

    /**
     * Bangun struktur tanggal dan kelompok minggu (Senin–Minggu) untuk bulan kalender.
     *
     * @return array{dates: array<int, array<string, mixed>>, weeks: array<int, array<string, mixed>>, default_week_index: int}
     */
    public function buildMonthCalendarAndWeeks(int $year, int $month): array
    {
        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $daysInMonth = $dtStart->daysInMonth;
        $nowWib = Carbon::now('Asia/Jakarta');
        $isCurrentMonth = ((int)$nowWib->year === $year && (int)$nowWib->month === $month);
        $todayDay = (int)$nowWib->day;
        $shortMonth = self::MONTH_SHORT_ID[$month] ?? (string)$month;

        $dates = [];
        $weeks = [];
        $weekIdx = 1;
        $currentWeekDays = [];
        $defaultWeekIndex = 1;

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $cur = Carbon::createFromDate($year, $month, $d);
            $dayNameEn = $cur->format('l');

            // Mulai minggu baru setiap Senin (kecuali tanggal 1 yang langsung masuk Minggu 1)
            if ($d > 1 && $dayNameEn === 'Monday') {
                $weeks[] = $this->formatWeekBucket($weekIdx, $currentWeekDays, $shortMonth, $isCurrentMonth, $todayDay);
                if ($isCurrentMonth && in_array($todayDay, $currentWeekDays, true)) {
                    $defaultWeekIndex = $weekIdx;
                }
                $weekIdx++;
                $currentWeekDays = [];
            }

            $currentWeekDays[] = $d;
            $dates[] = [
                'day'         => $d,
                'date'        => $cur->format('Y-m-d'),
                'day_name'    => self::DAY_NAMES_ID[$dayNameEn] ?? substr($dayNameEn, 0, 3),
                'day_name_en' => $dayNameEn,
                'is_weekend'  => in_array($dayNameEn, ['Saturday', 'Sunday'], true),
                'is_today'    => $isCurrentMonth && $d === $todayDay,
                'week_index'  => $weekIdx,
            ];
        }

        if (!empty($currentWeekDays)) {
            $weeks[] = $this->formatWeekBucket($weekIdx, $currentWeekDays, $shortMonth, $isCurrentMonth, $todayDay);
            if ($isCurrentMonth && in_array($todayDay, $currentWeekDays, true)) {
                $defaultWeekIndex = $weekIdx;
            }
        }

        return [
            'dates'              => $dates,
            'weeks'              => $weeks,
            'default_week_index' => $defaultWeekIndex,
        ];
    }

    private function formatWeekBucket(int $weekIdx, array $days, string $shortMonth, bool $isCurrentMonth, int $todayDay): array
    {
        $startDay = $days[0];
        $endDay = end($days);
        $rangeLabel = ($startDay === $endDay)
            ? "{$startDay} {$shortMonth}"
            : "{$startDay}–{$endDay} {$shortMonth}";

        return [
            'week_index'      => $weekIdx,
            'label'           => "Minggu {$weekIdx}",
            'range_label'     => $rangeLabel,
            'start_day'       => $startDay,
            'end_day'         => $endDay,
            'days'            => $days,
            'is_current_week' => $isCurrentMonth && in_array($todayDay, $days, true),
        ];
    }

    /**
     * Pembaca sheet Excel/CSV lintas format (digunakan juga oleh LabulImportService).
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    public function readRawSheets(string $filePath, string $ext = 'xlsx'): array
    {
        if (strtolower($ext) === 'csv') {
            return [['name' => 'CSV', 'rows' => $this->readCsvSheet($filePath)]];
        }
        return $this->readSpreadsheetSheets($filePath, $ext);
    }

    /**
     * Baca workbook Excel dengan memprioritaskan sheet GABUNGAN bila ada dan membatasi kolom/baris.
     * Jika PhpOffice\PhpSpreadsheet tidak tersedia di server, gunakan native reader ZIP+XML untuk .xlsx.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    private function readSpreadsheetSheets(string $filePath, string $ext = 'xlsx'): array
    {
        if (!class_exists(IOFactory::class)) {
            if ($ext === 'xls') {
                throw new \InvalidArgumentException(
                    'Format .xls lawas membutuhkan pustaka PhpSpreadsheet di server. Silakan simpan ulang sebagai .xlsx atau .csv.'
                );
            }
            return $this->readXlsxSheetsNative($filePath);
        }

        if ($ext === 'xlsx' && class_exists(\ZipArchive::class)) {
            try {
                $reader = IOFactory::createReaderForFile($filePath);
            } catch (\Throwable) {
                return $this->readXlsxSheetsNative($filePath);
            }
        } else {
            $reader = IOFactory::createReaderForFile($filePath);
        }

        $reader->setReadDataOnly(true);

        $targetSheetNames = [];
        if (method_exists($reader, 'listWorksheetNames')) {
            $allNames = $reader->listWorksheetNames($filePath);
            $targetSheetNames = $this->selectPrioritySheetNames($allNames);

            if (!empty($targetSheetNames) && method_exists($reader, 'setLoadSheetsOnly')) {
                $reader->setLoadSheetsOnly($targetSheetNames);
            }
        }

        // Batasi pembacaan hingga 80 kolom dan 2500 baris untuk mencegah bottleneck memori akibat format sel kosong hingga kolom XFD
        if (method_exists($reader, 'setReadFilter') && interface_exists(IReadFilter::class)) {
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($row > 2500) {
                        return false;
                    }
                    return Coordinate::columnIndexFromString($columnAddress) <= 80;
                }
            });
        }

        $spreadsheet = $reader->load($filePath);
        $result = [];

        foreach ($spreadsheet->getAllSheets() as $ws) {
            $sheetName = $ws->getTitle();
            $hRow = min(2500, $ws->getHighestDataRow());
            $hColIdx = min(79, Coordinate::columnIndexFromString($ws->getHighestDataColumn()) - 1);
            if ($hRow < 2 || $hColIdx < 2) {
                continue;
            }

            $rows = [];
            for ($r = 1; $r <= $hRow; $r++) {
                $rowArr = [];
                for ($c = 0; $c <= $hColIdx; $c++) {
                    $cell = $ws->getCell([$c + 1, $r]);
                    $rawVal = $cell->getValue();
                    if (is_string($rawVal) && str_starts_with($rawVal, '=')) {
                        $calc = $cell->getOldCalculatedValue();
                        $rowArr[] = ($calc !== null && $calc !== '') ? $calc : $rawVal;
                    } else {
                        $rowArr[] = $rawVal;
                    }
                }
                $rows[] = $rowArr;
            }

            $result[] = [
                'name' => $sheetName,
                'rows' => $rows,
            ];
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $result;
    }

    /**
     * Tentukan daftar nama sheet prioritas (dahulukan sheet GABUNGAN bila ada).
     *
     * @param string[] $allNames
     * @return string[]
     */
    private function selectPrioritySheetNames(array $allNames): array
    {
        foreach ($allNames as $name) {
            $upper = strtoupper(trim($name));
            if ($upper === 'GABUNGAN' || preg_match('/^JADWAL\s*GABUNGAN|ALL\s*LAYANAN/i', $upper)) {
                return [$name];
            }
        }

        $targets = [];
        foreach ($allNames as $name) {
            $skip = false;
            foreach (self::SKIP_SHEET_PATTERNS as $pat) {
                if (preg_match($pat, trim($name))) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip) {
                $targets[] = $name;
            }
        }

        return $targets;
    }

    /**
     * Buka arsip .xlsx memakai ZipArchive atau fallback Pure-PHP ZIP.
     *
     * @return array{get: \Closure(string): ?string, list: \Closure(): array<int, string>, close: ?\Closure(): void}
     */
    public function openXlsxZipReader(string $filePath, bool $forcePurePhpZip = false): array
    {
        if (!$forcePurePhpZip && class_exists(\ZipArchive::class)) {
            $za = new \ZipArchive();
            if ($za->open($filePath) !== true) {
                throw new \RuntimeException('File .xlsx tidak dapat dibuka sebagai arsip ZIP yang valid.');
            }
            return [
                'get' => function (string $name) use ($za): ?string {
                    $content = $za->getFromName($name);
                    if ($content !== false) {
                        return $content;
                    }
                    $idx = $za->locateName($name, \ZipArchive::FL_NOCASE);
                    if ($idx !== false) {
                        $c2 = $za->getFromIndex($idx);
                        return $c2 !== false ? $c2 : null;
                    }
                    return null;
                },
                'list' => function () use ($za): array {
                    $names = [];
                    for ($i = 0; $i < $za->numFiles; $i++) {
                        $names[] = (string)$za->getNameIndex($i);
                    }
                    return $names;
                },
                'close' => fn() => $za->close(),
            ];
        }

        $pure = $this->openPurePhpZipArchive($filePath);
        return [
            'get'   => $pure['get'],
            'list'  => $pure['list'],
            'close' => null,
        ];
    }

    /**
     * Reader .xlsx native berbasis ZipArchive + SimpleXML, dengan fallback Pure-PHP ZIP (PKZIP + gzinflate) bila ekstensi php-zip tidak terpasang.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    public function readXlsxSheetsNative(string $filePath, bool $forcePurePhpZip = false): array
    {
        $reader = $this->openXlsxZipReader($filePath, $forcePurePhpZip);
        $getEntry = $reader['get'];
        $listNames = $reader['list'];
        $closer = $reader['close'];

        try {
            // 1. Baca Shared Strings
            $sharedStrings = [];
            $sstContent = $getEntry('xl/sharedStrings.xml');
            if ($sstContent !== null) {
                $sstXml = @simplexml_load_string($sstContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($sstXml !== false) {
                    foreach ($sstXml->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string)$si->t;
                        } elseif (isset($si->r)) {
                            $buf = '';
                            foreach ($si->r as $run) {
                                $buf .= (string)($run->t ?? '');
                            }
                            $sharedStrings[] = $buf;
                        } else {
                            $sharedStrings[] = '';
                        }
                    }
                }
            }

            // 2. Peta nama & lokasi sheet dari workbook.xml + workbook.xml.rels
            $sheetEntries = [];
            $wbContent = $getEntry('xl/workbook.xml');
            $relsContent = $getEntry('xl/_rels/workbook.xml.rels');
            if ($wbContent !== null && $relsContent !== null) {
                $wbXml = @simplexml_load_string($wbContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                $relsXml = @simplexml_load_string($relsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wbXml !== false && $relsXml !== false) {
                    $relTargets = [];
                    foreach ($relsXml->Relationship as $rel) {
                        $id = (string)($rel['Id'] ?? '');
                        $target = ltrim(str_replace('\\', '/', (string)($rel['Target'] ?? '')), '/');
                        $target = preg_replace('#^(\.\./|\./)+#', '', $target);
                        if ($id !== '' && $target !== '') {
                            $relTargets[$id] = str_starts_with($target, 'xl/') ? $target : ('xl/' . $target);
                        }
                    }
                    if (isset($wbXml->sheets->sheet)) {
                        foreach ($wbXml->sheets->sheet as $sheetNode) {
                            $sheetTitle = (string)($sheetNode['name'] ?? '');
                            $rAttrs = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                            $rId = (string)($rAttrs['id'] ?? '');
                            if ($rId !== '' && isset($relTargets[$rId])) {
                                $sheetEntries[] = [
                                    'name' => $sheetTitle ?: basename($relTargets[$rId]),
                                    'path' => $relTargets[$rId],
                                ];
                            }
                        }
                    }
                }
            }

            if (empty($sheetEntries)) {
                $paths = [];
                foreach ($listNames() as $name) {
                    if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                        $paths[] = $name;
                    }
                }
                natsort($paths);
                foreach ($paths as $idx => $p) {
                    $sheetEntries[] = ['name' => 'Sheet ' . ($idx + 1), 'path' => $p];
                }
            } else {
                $priorityNames = $this->selectPrioritySheetNames(array_column($sheetEntries, 'name'));
                if (!empty($priorityNames)) {
                    $allowed = array_flip($priorityNames);
                    $filtered = array_values(array_filter(
                        $sheetEntries,
                        fn($e) => isset($allowed[$e['name']])
                    ));
                    if (!empty($filtered)) {
                        $sheetEntries = $filtered;
                    }
                }
            }

            // 3. Parse worksheet target (maks 2500 baris & 80 kolom)
            $result = [];
            foreach ($sheetEntries as $entry) {
                $wsContent = $getEntry($entry['path']);
                if ($wsContent === null) {
                    continue;
                }
                $wsXml = @simplexml_load_string($wsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wsXml === false || !isset($wsXml->sheetData->row)) {
                    continue;
                }

                $rows = [];
                foreach ($wsXml->sheetData->row as $rowNode) {
                    $rIdx = isset($rowNode['r']) ? max(0, ((int)$rowNode['r']) - 1) : count($rows);
                    if ($rIdx >= 2500) {
                        break;
                    }
                    while (count($rows) < $rIdx) {
                        $rows[] = [];
                    }

                    $rowArr = [];
                    $cursor = 0;
                    foreach ($rowNode->c as $cellNode) {
                        $ref = (string)($cellNode['r'] ?? '');
                        if ($ref !== '' && preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
                            $cIdx = $this->excelColLettersToIndex($m[1]);
                        } else {
                            $cIdx = $cursor;
                        }
                        $cursor = $cIdx + 1;
                        if ($cIdx >= 80) {
                            continue;
                        }

                        $type = (string)($cellNode['t'] ?? '');
                        if ($type === 's') {
                            $val = $sharedStrings[(int)$cellNode->v] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cellNode->is->t)) {
                                $val = (string)$cellNode->is->t;
                            } elseif (isset($cellNode->is->r)) {
                                $val = '';
                                foreach ($cellNode->is->r as $run) {
                                    $val .= (string)($run->t ?? '');
                                }
                            } else {
                                $val = '';
                            }
                        } elseif ($type === 'b') {
                            $val = ((string)($cellNode->v ?? '') === '1') ? 'TRUE' : 'FALSE';
                        } elseif ($type === 'e') {
                            $val = '';
                        } elseif (isset($cellNode->v) && (string)$cellNode->v !== '') {
                            $val = (string)$cellNode->v;
                        } elseif (isset($cellNode->f)) {
                            $val = '=' . (string)$cellNode->f;
                        } else {
                            $val = '';
                        }

                        $rowArr[$cIdx] = $val;
                    }

                    if (!empty($rowArr)) {
                        $lastKey = max(array_keys($rowArr));
                        $dense = [];
                        for ($k = 0; $k <= $lastKey; $k++) {
                            $dense[] = $rowArr[$k] ?? '';
                        }
                        $rows[$rIdx] = $dense;
                    } else {
                        $rows[$rIdx] = [];
                    }
                }

                if (count($rows) >= 2) {
                    $result[] = [
                        'name' => $entry['name'],
                        'rows' => array_values($rows),
                    ];
                }
            }

            return $result;
        } finally {
            if ($closer !== null) {
                $closer();
            }
        }
    }

    /**
     * Pembaca arsip ZIP murni berbasis Central Directory + gzinflate tanpa memerlukan ekstensi php-zip.
     *
     * @return array{get: \Closure(string): ?string, list: \Closure(): array<int, string>}
     */
    private function openPurePhpZipArchive(string $filePath): array
    {
        if (!function_exists('gzinflate')) {
            throw new \RuntimeException('Ekstensi PHP zip dan zlib tidak tersedia di server untuk membaca file .xlsx.');
        }

        $bin = @file_get_contents($filePath);
        if ($bin === false || strlen($bin) < 22) {
            throw new \RuntimeException('File .xlsx tidak dapat dibaca.');
        }

        $len = strlen($bin);
        $minSearch = max(0, $len - 65557);
        $eocdPos = strrpos($bin, "\x50\x4b\x05\x06", $minSearch);
        if ($eocdPos === false) {
            throw new \RuntimeException('File .xlsx bukan arsip PKZIP yang valid (EOCD tidak ditemukan).');
        }

        $eocd = unpack('vtotalEntries/VcdSize/VcdOffset', substr($bin, $eocdPos + 10, 10));
        $totalEntries = (int)($eocd['totalEntries'] ?? 0);
        $cdOffset = (int)($eocd['cdOffset'] ?? 0);

        $index = [];
        $indexLower = [];
        $pos = $cdOffset;

        for ($i = 0; $i < $totalEntries && ($pos + 46) <= $eocdPos; $i++) {
            if (substr($bin, $pos, 4) !== "\x50\x4b\x01\x02") {
                break;
            }
            // Offset header Central Directory: method at +10, compSize at +20, nameLen at +28, extraLen at +30, commentLen at +32, localHeaderOffset at +42
            $methodHdr = unpack('vmethod', substr($bin, $pos + 10, 2));
            $sizesHdr = unpack('VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen', substr($bin, $pos + 20, 14));
            $localHdr = unpack('VlocalOffset', substr($bin, $pos + 42, 4));

            $nameLen = (int)$sizesHdr['nameLen'];
            $extraLen = (int)$sizesHdr['extraLen'];
            $commentLen = (int)$sizesHdr['commentLen'];
            $entryName = str_replace('\\', '/', substr($bin, $pos + 46, $nameLen));

            $meta = [
                'method'      => (int)$methodHdr['method'],
                'compSize'    => (int)$sizesHdr['compSize'],
                'localOffset' => (int)$localHdr['localOffset'],
            ];
            $index[$entryName] = $meta;
            $indexLower[strtolower($entryName)] = $meta;

            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        if (empty($index)) {
            throw new \RuntimeException('Struktur arsip file .xlsx kosong atau tidak valid.');
        }

        $getEntry = function (string $name) use (&$bin, $index, $indexLower, $len): ?string {
            $norm = ltrim(str_replace('\\', '/', $name), '/');
            $meta = $index[$norm] ?? ($indexLower[strtolower($norm)] ?? null);
            if ($meta === null) {
                return null;
            }
            $lo = $meta['localOffset'];
            if ($lo + 30 > $len || substr($bin, $lo, 4) !== "\x50\x4b\x03\x04") {
                return null;
            }
            $lSizes = unpack('vnameLen/vextraLen', substr($bin, $lo + 26, 4));
            $dataOffset = $lo + 30 + (int)$lSizes['nameLen'] + (int)$lSizes['extraLen'];
            $compSize = $meta['compSize'];
            if ($dataOffset + $compSize > $len) {
                return null;
            }
            $raw = substr($bin, $dataOffset, $compSize);
            if ($meta['method'] === 0) {
                return $raw;
            }
            if ($meta['method'] === 8) {
                $inflated = @gzinflate($raw);
                return $inflated !== false ? $inflated : null;
            }
            return null;
        };

        $listNames = fn(): array => array_keys($index);

        return [
            'get'  => $getEntry,
            'list' => $listNames,
        ];
    }

    public function colLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $num = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $num = $num * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return max(0, $num - 1);
    }

    private function excelColLettersToIndex(string $letters): int
    {
        return $this->colLettersToIndex($letters);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readCsvSheet(string $filePath): array
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return [];
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return [];
        }

        $delimiter = ',';
        $commaCount = substr_count($firstLine, ',');
        $semicolonCount = substr_count($firstLine, ';');
        $tabCount = substr_count($firstLine, "\t");

        if ($semicolonCount > $commaCount && $semicolonCount > $tabCount) {
            $delimiter = ';';
        } elseif ($tabCount > $commaCount && $tabCount > $semicolonCount) {
            $delimiter = "\t";
        }

        rewind($handle);
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $rows = [];
        while (($row = fgetcsv($handle, 10000, $delimiter)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Ekstrak posisi kolom identitas, kolom tanggal, dan baris data mentah dari satu sheet.
     *
     * @param array<int, array<int, mixed>> $rows
     * @return ?array<string, mixed>
     */
    private function extractDateHeaderAndRows(array $rows, string $sheetName): ?array
    {
        $rowCount = count($rows);
        if ($rowCount < 2) {
            return null;
        }

        // 1. Cari baris header identitas (NO / NAMA / LAYANAN)
        $headerRowIdx = null;
        $colMap = [
            'no'               => null,
            'nama'             => null,
            'email_corpo'      => null,
            'nip'              => null,
            'username_sip'     => null,
            'finger_id'        => null,
            'gender'           => null,
            'level'            => null,
            'layanan'          => null,
            'team_leader'      => null,
            'kesesuaian'       => null,
        ];

        $scanLimit = min(15, $rowCount);
        for ($r = 0; $r < $scanLimit; $r++) {
            $foundNama = null;
            $tempMap = $colMap;

            foreach ($rows[$r] as $cIdx => $rawCell) {
                $val = strtoupper(preg_replace('/\s+/', ' ', trim((string)$rawCell)));
                if ($val === '') {
                    continue;
                }
                if ($val === 'NO') $tempMap['no'] = $cIdx;
                elseif ($val === 'NAMA' || $val === 'NAME' || $val === 'NAMA NAKER') $foundNama = $cIdx;
                elseif (in_array($val, ['EMAIL CORPO', 'EMAIL'], true)) $tempMap['email_corpo'] = $cIdx;
                elseif ($val === 'NIP') $tempMap['nip'] = $cIdx;
                elseif (in_array($val, ['USERNAME SIP', 'SIP', 'ACCOUNT', 'USERNAME'], true)) $tempMap['username_sip'] = $cIdx;
                elseif (in_array($val, ['NO AKUN FINGER', 'NO FINGER', 'FINGER', 'FINGER ID', 'ID FINGER'], true)) $tempMap['finger_id'] = $cIdx;
                elseif (in_array($val, ['JENIS KELAMIN', 'JK', 'GENDER'], true)) $tempMap['gender'] = $cIdx;
                elseif ($val === 'LEVEL') $tempMap['level'] = $cIdx;
                elseif (in_array($val, ['LAYANAN', 'JABATAN', 'KANAL'], true)) $tempMap['layanan'] = $cIdx;
                elseif (in_array($val, ['TEAM LEADER', 'TL', 'TEAM_LEADER'], true)) $tempMap['team_leader'] = $cIdx;
                elseif (str_contains($val, 'KESESUAIAN')) $tempMap['kesesuaian'] = $cIdx;
            }

            if ($foundNama !== null && ($tempMap['layanan'] !== null || $tempMap['no'] !== null || $tempMap['username_sip'] !== null)) {
                $headerRowIdx = $r;
                $colMap = $tempMap;
                $colMap['nama'] = $foundNama;
                break;
            }
        }

        if ($headerRowIdx === null || $colMap['nama'] === null) {
            return null;
        }

        // Batas kanan metadata agar pencarian kolom tanggal tidak salah mengira kolom NO atau FINGER sebagai tanggal
        $metaIndices = array_values(array_filter($colMap, fn($v) => $v !== null));
        $lastLeftMetaIdx = max(array_filter($metaIndices, fn($idx) => $idx < 15) ?: [1]);
        $dateScanStartCol = max($lastLeftMetaIdx + 1, $colMap['nama'] + 1);

        // 2. Cari baris tanggal (di headerRowIdx .. headerRowIdx + 3)
        $dateRowIdx = null;
        $dateColumnsByYm = [];
        $plainDayColumns = [];
        $periodCounts = [];

        $maxDateScanRow = min($rowCount - 1, $headerRowIdx + 3);
        for ($r = $headerRowIdx; $r <= $maxDateScanRow; $r++) {
            $parsedDateCols = [];
            $plainCols = [];
            $lastResolvedCarbon = null;

            $rowCells = $rows[$r];
            $maxC = count($rowCells);
            for ($c = $dateScanStartCol; $c < $maxC; $c++) {
                $cellVal = $rowCells[$c] ?? null;

                // Stop saat mencapai blok ringkasan shift di sisi kanan
                $upperHeaderAtC = strtoupper(trim((string)($rows[$headerRowIdx][$c] ?? '')));
                if ($upperHeaderAtC === 'JUMLAH SHIFT' || $upperHeaderAtC === 'TOTAL HARI KERJA') {
                    break;
                }

                $dt = $this->parseHeaderDateValue($cellVal, $lastResolvedCarbon);
                if ($dt !== null) {
                    $parsedDateCols[$c] = $dt;
                    $lastResolvedCarbon = $dt;
                } elseif (is_numeric($cellVal) && (int)$cellVal >= 1 && (int)$cellVal <= 31 && (string)(int)$cellVal === trim((string)$cellVal)) {
                    $plainCols[$c] = (int)$cellVal;
                }
            }

            if (count($parsedDateCols) >= 7) {
                $dateRowIdx = $r;
                foreach ($parsedDateCols as $cIdx => $dt) {
                    $ym = $dt->format('Y-m');
                    $dateColumnsByYm[$ym][$cIdx] = (int)$dt->day;
                    $periodCounts[$ym] = ($periodCounts[$ym] ?? 0) + 1;
                }
                break;
            }

            if (count($plainCols) >= 7 && $dateRowIdx === null) {
                $dateRowIdx = $r;
                $plainDayColumns = $plainCols;
            }
        }

        if ($dateRowIdx === null || (empty($dateColumnsByYm) && empty($plainDayColumns))) {
            return null;
        }

        // 3. Ekstrak baris data naker dimulai setelah $dateRowIdx
        $rawRows = [];
        for ($r = $dateRowIdx + 1; $r < $rowCount; $r++) {
            $row = $rows[$r];
            $col0Upper = strtoupper(trim((string)($row[0] ?? '')));
            $col1Raw = trim((string)($row[$colMap['nama']] ?? ''));
            $col1Upper = strtoupper($col1Raw);

            // Hentikan pembacaan saat memasuki tabel ringkasan bawah Excel (TOTAL SHIFTING AGENT / TARGET FSS / TOLERANSI)
            if (
                str_contains($col0Upper, 'TOTAL SHIFTING')
                || str_contains($col0Upper, 'TARGET FSS')
                || str_contains($col0Upper, 'TOLERANSI')
                || $col0Upper === 'ON DUTY'
                || $col0Upper === 'OFF DUTY'
            ) {
                break;
            }

            if ($col1Raw === '' || $col1Raw === '0' || $col1Upper === 'NAMA' || $col1Upper === 'NAME') {
                continue;
            }

            if (in_array($col1Upper, ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true)) {
                continue;
            }

            $noRaw = $colMap['no'] !== null ? trim((string)($row[$colMap['no']] ?? '')) : '';
            if ($noRaw !== '' && !is_numeric($noRaw)) {
                continue;
            }

            $layananRaw = $colMap['layanan'] !== null ? trim((string)($row[$colMap['layanan']] ?? '')) : '';
            if ($layananRaw === '0' || in_array(strtoupper($layananRaw), ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true)) {
                $layananRaw = '';
            }

            $tlRaw = $colMap['team_leader'] !== null ? trim((string)($row[$colMap['team_leader']] ?? '')) : '';
            if ($tlRaw === '0' || $tlRaw === '-') {
                $tlRaw = '';
            }

            $fingerRaw = $colMap['finger_id'] !== null ? trim((string)($row[$colMap['finger_id']] ?? '')) : '';
            if ($fingerRaw === '0' || $fingerRaw === '-') {
                $fingerRaw = '';
            }

            $genderRaw = $colMap['gender'] !== null ? strtoupper(trim((string)($row[$colMap['gender']] ?? ''))) : '';
            if ($genderRaw === 'LAKI-LAKI') $genderRaw = 'PRIA';
            elseif ($genderRaw === 'PEREMPUAN') $genderRaw = 'WANITA';
            elseif (!in_array($genderRaw, ['PRIA', 'WANITA'], true)) $genderRaw = '';

            $levelRaw = $colMap['level'] !== null ? trim((string)($row[$colMap['level']] ?? '')) : '';
            if ($levelRaw === '0') $levelRaw = '';

            $sipRaw = $colMap['username_sip'] !== null ? trim((string)($row[$colMap['username_sip']] ?? '')) : '';
            if ($sipRaw === '0' || str_starts_with($sipRaw, '=')) $sipRaw = '';

            $emailRaw = $colMap['email_corpo'] !== null ? trim((string)($row[$colMap['email_corpo']] ?? '')) : '';
            if ($emailRaw === '0' || str_starts_with($emailRaw, '=')) $emailRaw = '';

            $nipRaw = $colMap['nip'] !== null ? trim((string)($row[$colMap['nip']] ?? '')) : '';
            if ($nipRaw === '0' || str_starts_with($nipRaw, '=')) $nipRaw = '';

            $kesesuaianRaw = $colMap['kesesuaian'] !== null ? trim((string)($row[$colMap['kesesuaian']] ?? '')) : '';
            if ($kesesuaianRaw === '0' || str_starts_with($kesesuaianRaw, '=')) $kesesuaianRaw = '';

            $rawRows[] = [
                'no'           => is_numeric($noRaw) ? (int)$noRaw : null,
                'nama'         => preg_replace('/\s+/', ' ', $col1Raw),
                'email_corpo'  => $emailRaw,
                'nip'          => $nipRaw,
                'username_sip' => $sipRaw,
                'finger_id'    => $fingerRaw,
                'gender'       => $genderRaw,
                'level'        => $levelRaw,
                'layanan'      => preg_replace('/\s+/', ' ', $layananRaw),
                'team_leader'  => preg_replace('/\s+/', ' ', $tlRaw),
                'kesesuaian'   => $kesesuaianRaw,
                'cells'        => $row,
            ];
        }

        if (empty($rawRows)) {
            return null;
        }

        return [
            'sheet_name'          => $sheetName,
            'date_columns_by_ym'  => $dateColumnsByYm,
            'plain_day_columns'   => $plainDayColumns,
            'period_counts'       => $periodCounts,
            'raw_rows'            => $rawRows,
        ];
    }

    private function parseHeaderDateValue(mixed $val, ?Carbon $prevDate = null): ?Carbon
    {
        if ($val === null || $val === '') {
            return null;
        }

        if ($val instanceof \DateTimeInterface) {
            return Carbon::instance($val);
        }

        $str = trim((string)$val);
        if ($str === '') {
            return null;
        }

        // Formula fallback e.g. =K5+1 when cached value is missing
        if (str_starts_with($str, '=')) {
            if ($prevDate !== null && preg_match('/^=[A-Z]+\d+\s*\+\s*1$/i', $str)) {
                return $prevDate->copy()->addDay();
            }
            return null;
        }

        // Excel serial date number (e.g. 46357 -> 2026-12-01)
        if (is_numeric($val)) {
            $num = (float)$val;
            if ($num >= 35000 && $num <= 80000) {
                try {
                    if (class_exists(ExcelDate::class)) {
                        return Carbon::instance(ExcelDate::excelToDateTimeObject($num));
                    }
                    // Fallback tanpa PhpSpreadsheet (Excel 1900 date system: serial 25569 = 1970-01-01)
                    $unixTs = (int)round(($num - 25569) * 86400);
                    return Carbon::createFromTimestampUTC($unixTs);
                } catch (\Throwable) {
                    return null;
                }
            }
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $str);
                if ($dt !== false) {
                    return $dt;
                }
            } catch (\Throwable) {
                // next
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str)) {
            try {
                return Carbon::parse($str);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function normalizeShiftCell(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        $str = strtoupper(trim((string)$val));
        if ($str === '' || $str === '-' || $str === '0' || str_starts_with($str, '=')) {
            return '';
        }
        return $str;
    }

    private function inferLayananFromSheetName(string $sheetName): string
    {
        $upper = strtoupper(trim($sheetName));
        if ($upper === '' || $upper === 'GABUNGAN' || $upper === 'CSV') {
            return 'Tanpa Layanan';
        }
        return match ($upper) {
            'INBOUND'                         => 'CSO INBOUND',
            'OUTBOUND'                        => 'CSO OUTBOUND',
            'EMAIL'                           => 'CSO EMAIL',
            'BACK OFFICE'                     => 'CSO BACK OFFICE',
            'DIGILIVE CHAT - DM'              => 'CSO DIGILIVE CHAT - DM',
            'DIGILIVE CHAT - MYICON+ (ICHAT)' => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'TECHNICAL SUPPORT'               => 'NON CSO - TECHNICAL SUPPORT',
            'DESK CONTROL'                    => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
            'TEAM LEADER'                     => 'NON CSO - MIDDLE MANAGEMENT TEAM LEADER',
            'QUALITY ASSURANCE'               => 'NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE',
            'TRAINER'                         => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            default                           => trim($sheetName),
        };
    }
}
