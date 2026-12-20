<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiRequest;
use App\Services\CutiRuleService;
use App\Services\FinalScheduleImportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CutiFinalScheduleController extends Controller
{
    private const MONTH_NAMES_ID = FinalScheduleImportService::MONTH_NAMES_ID;
    private const SPREADSHEET_EXTS = ['xlsx', 'xls', 'csv', 'txt'];

    public function __construct(
        private FinalScheduleImportService $importService,
        private CutiRuleService $ruleService
    ) {
    }

    private function isManager($user): bool
    {
        return $user && ($user->hasRole('DC') || $user->hasRole('SPV') || $user->hasRole('Admin'));
    }

    /**
     * Daftar jadwal final yang telah di-upload DC.
     */
    public function index(Request $request): JsonResponse
    {
        $query = CutiFinalSchedule::with('uploader:id,name,email,jabatan');

        if ($request->filled('tahun')) {
            $query->where('tahun', (int)$request->input('tahun'));
        }
        if ($request->filled('bulan')) {
            $query->where('bulan', (int)$request->input('bulan'));
        }
        if ($request->filled('layanan')) {
            $query->where('layanan', trim((string)$request->input('layanan')));
        }
        if ($request->boolean('only_imported', false)) {
            $query->where('imported_nakers_count', '>', 0);
        }
        if ($request->filled('search')) {
            $q = trim((string)$request->input('search'));
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'LIKE', "%{$q}%")
                    ->orWhere('original_filename', 'LIKE', "%{$q}%")
                    ->orWhere('layanan', 'LIKE', "%{$q}%")
                    ->orWhere('notes', 'LIKE', "%{$q}%");
            });
        }

        $items = $query->orderBy('tahun', 'desc')
            ->orderBy('bulan', 'desc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(function (CutiFinalSchedule $item) {
                $item->periode_label = (self::MONTH_NAMES_ID[$item->bulan] ?? $item->bulan) . ' ' . $item->tahun;
                $item->has_file = (bool)($item->file_path && Storage::disk('public')->exists($item->file_path));
                return $item;
            });

        return response()->json([
            'success' => true,
            'data'    => $items,
        ]);
    }

    /**
     * Deteksi otomatis & preview isi file Jadwal Final (.xlsx/.xls/.csv) sebelum diunggah/impor.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->isManager($user)) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak melakukan preview Jadwal Final.',
            ], 403);
        }

        $request->validate([
            'file'  => ['required', 'file', 'mimes:xlsx,xls,csv,txt,pdf,jpg,jpeg,png', 'max:20480'],
            'tahun' => ['nullable', 'integer', 'min:2020', 'max:2050'],
            'bulan' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');

        if (!in_array($ext, self::SPREADSHEET_EXTS, true)) {
            return response()->json([
                'success'        => true,
                'is_spreadsheet' => false,
                'message'        => 'File non-spreadsheet akan disimpan sebagai arsip dokumen Jadwal Final.',
            ]);
        }

        try {
            $prefYear = $request->filled('tahun') ? (int)$request->input('tahun') : null;
            $prefMonth = $request->filled('bulan') ? (int)$request->input('bulan') : null;

            $parsed = $this->importService->parseSpreadsheet(
                $file->getRealPath(),
                $ext,
                $prefYear,
                $prefMonth,
                true
            );
            $changeSummary = $this->importService->analyzeAndSyncScheduleChanges($parsed, false, $user);
        } catch (\Throwable $e) {
            return response()->json([
                'success'        => false,
                'is_spreadsheet' => true,
                'message'        => 'Gagal mendeteksi isi file jadwal: ' . $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success'             => true,
            'is_spreadsheet'      => true,
            'detected_year'       => $parsed['tahun'],
            'detected_month'      => $parsed['bulan'],
            'detected_month_name' => $parsed['month_name'],
            'detected_layanan'    => $parsed['detected_layanan'],
            'is_combined'         => $parsed['is_combined'],
            'source_sheet'        => $parsed['source_sheet'],
            'days_in_month'       => $parsed['days_in_month'],
            'dates'               => $parsed['dates'],
            'weeks'               => $parsed['weeks'],
            'default_week_index'  => $parsed['default_week_index'],
            'nakers_count'        => $parsed['nakers_count'],
            'entries_count'       => $parsed['entries_count'],
            'layanans_count'      => $parsed['layanans_count'],
            'layanans'            => $parsed['layanans'],
            'layanans_breakdown'  => $parsed['layanans_breakdown'],
            'shift_summary'       => $parsed['shift_summary'],
            'change_summary'      => $changeSummary,
            'preview_nakers'      => $parsed['nakers'],
        ]);
    }

    /**
     * Upload & Import file Jadwal Final (.xlsx/.xls/.csv/.pdf/.jpg/.png) dan opsional mengesahkan jadwal ACC bulan terkait.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->isManager($user)) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengunggah Jadwal Final.',
            ], 403);
        }

        $validated = $request->validate([
            'file'                  => ['required', 'file', 'mimes:xlsx,xls,csv,txt,pdf,jpg,jpeg,png', 'max:20480'],
            'tahun'                 => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'                 => ['required', 'integer', 'min:1', 'max:12'],
            'layanan'               => ['nullable', 'string', 'max:255'],
            'title'                 => ['nullable', 'string', 'max:255'],
            'notes'                 => ['nullable', 'string', 'max:1000'],
            'mark_company_approved' => ['nullable', 'boolean'],
            'auto_detect_period'    => ['nullable', 'boolean'],
        ]);

        $uploadedFile = $request->file('file');
        $originalFilename = $uploadedFile->getClientOriginalName();
        $ext = strtolower($uploadedFile->getClientOriginalExtension() ?: 'bin');
        $mimeType = $uploadedFile->getClientMimeType() ?: $uploadedFile->getMimeType();
        $fileSize = (int)$uploadedFile->getSize();

        $tahun = (int)$validated['tahun'];
        $bulan = (int)$validated['bulan'];
        $layananInput = trim((string)($validated['layanan'] ?? ''));
        $autoDetectPeriod = filter_var($request->input('auto_detect_period', false), FILTER_VALIDATE_BOOLEAN);

        $parsed = null;
        if (in_array($ext, self::SPREADSHEET_EXTS, true)) {
            try {
                $parsed = $this->importService->parseSpreadsheet(
                    $uploadedFile->getRealPath(),
                    $ext,
                    $tahun,
                    $bulan,
                    $autoDetectPeriod
                );
            } catch (\Throwable $e) {
                return response()->json([
                    'message' => 'Gagal mengimpor file Jadwal Final: ' . $e->getMessage(),
                ], 422);
            }

            if ($autoDetectPeriod) {
                $tahun = (int)$parsed['tahun'];
                $bulan = (int)$parsed['bulan'];
            }
        }

        if ($parsed !== null) {
            if ($layananInput === '' || strtoupper($layananInput) === 'ALL LAYANAN') {
                $layanan = $parsed['detected_layanan'] ?: 'ALL LAYANAN';
            } else {
                $layanan = $parsed['is_combined'] ? 'ALL LAYANAN' : $layananInput;
            }
        } else {
            $layanan = $layananInput ?: 'ALL LAYANAN';
        }

        $monthLabel = self::MONTH_NAMES_ID[$bulan] ?? (string)$bulan;
        $title = trim((string)($validated['title'] ?? '')) ?: "Jadwal Final {$monthLabel} {$tahun} ({$layanan})";
        $notes = trim((string)($validated['notes'] ?? '')) ?: null;
        $markCompanyApproved = filter_var($request->input('mark_company_approved', false), FILTER_VALIDATE_BOOLEAN);

        $storedName = sprintf('%04d_%02d_%s.%s', $tahun, $bulan, Str::uuid()->toString(), $ext);
        Storage::disk('public')->putFileAs('cuti_final_schedules', $uploadedFile, $storedName);
        $storedPath = 'cuti_final_schedules/' . $storedName;

        $approvedCount = 0;

        DB::beginTransaction();
        try {
            if ($markCompanyApproved) {
                $dtStart = Carbon::createFromDate($tahun, $bulan, 1)->startOfMonth();
                $dtEnd = Carbon::createFromDate($tahun, $bulan, 1)->endOfMonth();

                $approveQuery = CutiRequest::whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])
                    ->where('company_approved', false)
                    ->where(function ($q) use ($dtStart, $dtEnd) {
                        $q->whereBetween('start_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                          ->orWhereBetween('end_date', [$dtStart->format('Y-m-d'), $dtEnd->format('Y-m-d')])
                          ->orWhere(function ($sub) use ($dtStart, $dtEnd) {
                              $sub->where('start_date', '<=', $dtStart->format('Y-m-d'))
                                  ->where('end_date', '>=', $dtEnd->format('Y-m-d'));
                          });
                    });

                if ($layanan !== 'ALL LAYANAN') {
                    $approveQuery->where('layanan', $layanan);
                }

                $approvedCount = $approveQuery->update([
                    'company_approved'    => true,
                    'company_approved_at' => now(),
                    'company_approved_by' => $user->id,
                    'company_notes'       => $notes ?: "Disahkan melalui Upload Jadwal Final {$monthLabel} {$tahun}",
                ]);
            }

            $record = CutiFinalSchedule::create([
                'title'                   => $title,
                'tahun'                   => $tahun,
                'bulan'                   => $bulan,
                'layanan'                 => $layanan,
                'original_filename'       => $originalFilename,
                'file_path'               => $storedPath,
                'mime_type'               => $mimeType,
                'file_size'               => $fileSize,
                'notes'                   => $notes,
                'source_sheet'            => $parsed['source_sheet'] ?? null,
                'imported_nakers_count'   => $parsed['nakers_count'] ?? 0,
                'imported_entries_count'  => $parsed['entries_count'] ?? 0,
                'imported_layanans'       => $parsed['layanans'] ?? null,
                'shift_summary'           => $parsed['shift_summary'] ?? null,
                'approved_requests_count' => $approvedCount,
                'uploaded_by'             => $user->id,
            ]);

            if ($parsed !== null) {
                $changeSummary = $this->importService->analyzeAndSyncScheduleChanges($parsed, true, $user, $record);
                $record->imported_nakers_count = $parsed['nakers_count'] ?? 0;
                $record->imported_entries_count = $parsed['entries_count'] ?? 0;
                $record->imported_layanans = $parsed['layanans'] ?? null;
                $record->shift_summary = $parsed['shift_summary'] ?? null;
                $record->change_summary = $changeSummary;
                $record->save();

                $this->importService->persistParsedEntries($record, $parsed);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('public')->delete($storedPath);
            return response()->json([
                'message' => 'Gagal menyimpan Jadwal Final: ' . $e->getMessage(),
            ], 422);
        }

        $record->load('uploader:id,name,email,jabatan');
        $record->periode_label = "{$monthLabel} {$tahun}";

        $parts = [];
        if ($parsed !== null) {
            $parts[] = "{$parsed['nakers_count']} naker ({$parsed['layanans_count']} layanan, {$parsed['entries_count']} sel jadwal) berhasil diimpor";
            $cs = $parsed['change_summary'] ?? [];
            if (!empty($cs['layanan_changed_count'])) {
                $parts[] = "{$cs['layanan_changed_count']} perubahan layanan dicatat";
            }
            if (!empty($cs['eliminated_resign_count'])) {
                $parts[] = "{$cs['eliminated_resign_count']} naker resign tereliminasi";
            }
            if (!empty($cs['resign_count'])) {
                $parts[] = "{$cs['resign_count']} tertanda RESIGN untuk bulan depan";
            }
        }
        if ($markCompanyApproved && $approvedCount > 0) {
            $parts[] = "{$approvedCount} pengajuan ACC DC ikut disahkan";
        }
        $extraMsg = !empty($parts) ? ' — ' . implode(' & ', $parts) . '.' : '.';

        return response()->json([
            'success' => true,
            'message' => "Jadwal Final \"{$record->title}\" berhasil diunggah{$extraMsg}",
            'data'    => $record,
        ], 201);
    }

    /**
     * Ambil matriks Jadwal Final terimpor untuk ditampilkan per minggu di Dashboard Agent (terfilter otomatis ke layanan agent tsb) maupun preview DC.
     */
    public function matrix(Request $request): JsonResponse
    {
        $user = $request->user();
        $isManager = $this->isManager($user);

        $nowWib = Carbon::now('Asia/Jakarta');
        $year = (int)($request->input('year') ?? $request->input('tahun') ?? $nowWib->year);
        if ($year < 2020 || $year > 2050) {
            $year = (int)$nowWib->year;
        }
        $month = (int)($request->input('month') ?? $request->input('bulan') ?? $nowWib->month);
        if ($month < 1 || $month > 12) {
            $month = (int)$nowWib->month;
        }

        $availablePeriods = CutiFinalSchedule::query()
            ->where('imported_nakers_count', '>', 0)
            ->select('tahun', 'bulan')
            ->distinct()
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->get()
            ->map(function ($row) {
                $label = (self::MONTH_NAMES_ID[$row->bulan] ?? $row->bulan) . ' ' . $row->tahun;
                return [
                    'tahun' => (int)$row->tahun,
                    'bulan' => (int)$row->bulan,
                    'label' => $label,
                ];
            })
            ->values()
            ->all();

        $specificScheduleId = ($isManager && $request->filled('final_schedule_id'))
            ? (int)$request->input('final_schedule_id')
            : null;

        $resolved = $this->importService->resolveActiveScheduleEntries($year, $month, $specificScheduleId);
        if ($resolved['schedule'] && $specificScheduleId !== null) {
            $year = (int)$resolved['schedule']->tahun;
            $month = (int)$resolved['schedule']->bulan;
        } elseif (
            $resolved['entries']->isEmpty()
            && $request->boolean('auto', false)
            && !empty($availablePeriods)
        ) {
            $year = $availablePeriods[0]['tahun'];
            $month = $availablePeriods[0]['bulan'];
            $resolved = $this->importService->resolveActiveScheduleEntries($year, $month);
        }

        $calendar = $this->importService->buildMonthCalendarAndWeeks($year, $month);
        $monthName = (self::MONTH_NAMES_ID[$month] ?? (string)$month) . ' ' . $year;
        $entries = $resolved['entries'];
        $schedule = $resolved['schedule'];
        if ($schedule && $entries->isNotEmpty()) {
            $this->importService->overlayActiveCtdOntoEntries($entries, $year, $month);
        }

        if (!$schedule || $entries->isEmpty()) {
            $fallbackLay = trim((string)($user->jabatan ?? ''));
            return response()->json([
                'has_schedule'       => false,
                'schedule'           => null,
                'available_periods'  => $availablePeriods,
                'month'              => $month,
                'year'               => $year,
                'month_name'         => $monthName,
                'days_in_month'      => count($calendar['dates']),
                'dates'              => $calendar['dates'],
                'weeks'              => $calendar['weeks'],
                'default_week_index' => $calendar['default_week_index'],
                'user_layanan'       => $fallbackLay,
                'is_layanan_locked'  => !$isManager,
                'my_entry'           => null,
                'layanans'           => [],
                'team_leaders'       => [],
                'shift_codes'        => [],
                'nakers'             => [],
            ]);
        }

        // Tentukan cakupan layanan:
        // - Non-manager (Agent / TS): WAJIB terkunci pada layanan user tersebut ("all naker pada layanan agent tersebut")
        // - Manager (DC / SPV / Admin): dapat memilih layanan atau melihat semua
        $userMatch = $this->importService->resolveUserMatchedLayanan($user, $entries);
        $isLayananLocked = !$isManager;

        $allScheduleLayanans = $entries->pluck('layanan')
            ->filter(fn($l) => trim((string)$l) !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $activeLayananLabel = '';
        if ($isLayananLocked) {
            $targetNormLay = $userMatch['norm_layanan'];
            $activeLayananLabel = $userMatch['layanan'];
            if ($targetNormLay === null || $targetNormLay === '') {
                $scopedEntries = collect();
            } else {
                $scopedEntries = $entries->filter(fn(CutiFinalScheduleEntry $e) => $e->norm_layanan === $targetNormLay);
                if ($scopedEntries->isEmpty()) {
                    $targetAlias = $this->importService->canonicalLayananAlias($activeLayananLabel);
                    $scopedEntries = $entries->filter(
                        fn(CutiFinalScheduleEntry $e) => $this->importService->canonicalLayananAlias($e->layanan) === $targetAlias
                    );
                    if ($scopedEntries->isNotEmpty()) {
                        $activeLayananLabel = $scopedEntries->first()->layanan;
                    }
                }
            }
            $availableLayanans = $activeLayananLabel !== '' ? [$activeLayananLabel] : [];
        } else {
            $reqLayanan = trim((string)$request->input('layanan', ''));
            $availableLayanans = $allScheduleLayanans;
            if ($reqLayanan !== '' && strtoupper($reqLayanan) !== 'ALL LAYANAN') {
                $reqNormLay = $this->importService->normalizeLayananKey($reqLayanan);
                $scopedEntries = $entries->filter(fn(CutiFinalScheduleEntry $e) => $e->norm_layanan === $reqNormLay);
                $activeLayananLabel = $scopedEntries->first()?->layanan ?: $reqLayanan;
            } else {
                $scopedEntries = $entries;
                $activeLayananLabel = count($allScheduleLayanans) === 1 ? $allScheduleLayanans[0] : 'ALL LAYANAN';
            }
        }

        $teamLeaders = $scopedEntries->pluck('team_leader')
            ->map(fn($tl) => trim((string)$tl))
            ->filter(fn($tl) => $tl !== '' && $tl !== '0')
            ->unique(fn($tl) => strtolower($tl))
            ->sort()
            ->values()
            ->all();

        $normCaller = $this->ruleService->normalizeName($user->name);
        $callerEmailLocal = strtolower(trim(explode('@', (string)$user->email)[0] ?? ''));

        $formatEntry = function (CutiFinalScheduleEntry $e, int $no) use ($user, $normCaller, $callerEmailLocal): array {
            $isMe = ($e->user_id && (int)$e->user_id === (int)$user->id)
                || ($normCaller !== '' && $e->norm_nama === $normCaller)
                || ($callerEmailLocal !== '' && strtolower(trim((string)$e->username_sip)) === $callerEmailLocal);

            return [
                'no'               => $no,
                'id'               => $e->id,
                'user_id'          => $e->user_id,
                'is_me'            => $isMe,
                'nama'             => $e->nama,
                'username_sip'     => $e->username_sip,
                'finger_id'        => $e->finger_id,
                'gender'           => $e->gender,
                'level'            => $e->level,
                'layanan'          => $e->layanan,
                'team_leader'      => $e->team_leader,
                'days'             => $e->days ?? [],
                'shift_summary'    => $e->shift_summary ?? [],
                'total_hari_kerja' => $e->total_hari_kerja,
                'total_hari'       => $e->total_hari,
                'is_resigned'      => (bool)$e->is_resigned,
                'prev_layanan'     => $e->prev_layanan,
                'change_status'    => $e->change_status,
                'change_notes'     => $e->change_notes,
            ];
        };

        $myEntryFormatted = null;
        if ($userMatch['self_entry']) {
            $myEntryFormatted = $formatEntry($userMatch['self_entry'], 0);
        }

        // Filter opsional Team Leader & Search
        $tlFilter = strtolower(trim((string)$request->input('team_leader', '')));
        $searchFilter = strtolower(trim((string)$request->input('search', '')));

        $filtered = $scopedEntries->filter(function (CutiFinalScheduleEntry $e) use ($tlFilter, $searchFilter) {
            if ($tlFilter !== '' && strtolower(trim((string)$e->team_leader)) !== $tlFilter) {
                return false;
            }
            if ($searchFilter !== '') {
                $haystack = strtolower(
                    $e->nama . ' ' . $e->username_sip . ' ' . ($e->team_leader ?? '') . ' ' . $e->layanan
                );
                if (!str_contains($haystack, $searchFilter)) {
                    return false;
                }
            }
            return true;
        })->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $shiftCodesSeen = [];
        $nakersList = [];
        foreach ($filtered as $idx => $entry) {
            $row = $formatEntry($entry, $idx + 1);
            if ($row['is_me'] && $myEntryFormatted === null) {
                $myEntryFormatted = $row;
            }
            foreach ($row['days'] as $code) {
                if ($code !== '') {
                    $shiftCodesSeen[$code] = true;
                }
            }
            $nakersList[] = $row;
        }

        return response()->json([
            'has_schedule'       => true,
            'schedule'           => [
                'id'                    => $schedule->id,
                'title'                 => $schedule->title,
                'tahun'                 => $schedule->tahun,
                'bulan'                 => $schedule->bulan,
                'month_name'            => (self::MONTH_NAMES_ID[$schedule->bulan] ?? $schedule->bulan) . ' ' . $schedule->tahun,
                'layanan'               => $schedule->layanan,
                'source_sheet'          => $schedule->source_sheet,
                'original_filename'     => $schedule->original_filename,
                'mime_type'             => $schedule->mime_type,
                'file_size'             => (int)($schedule->file_size ?? 0),
                'has_file'              => (bool)($schedule->file_path && Storage::disk('public')->exists($schedule->file_path)),
                'imported_nakers_count' => $schedule->imported_nakers_count,
                'change_summary'        => $schedule->change_summary ?? null,
                'uploader_name'         => $schedule->uploader?->name ?? 'Desk Control',
                'uploaded_at'           => $schedule->created_at?->toIso8601String(),
            ],
            'available_periods'  => $availablePeriods,
            'month'              => $month,
            'year'               => $year,
            'month_name'         => $monthName,
            'days_in_month'      => count($calendar['dates']),
            'dates'              => $calendar['dates'],
            'weeks'              => $calendar['weeks'],
            'default_week_index' => $calendar['default_week_index'],
            'user_layanan'       => $activeLayananLabel,
            'total_in_layanan'   => $scopedEntries->count(),
            'is_layanan_locked'  => $isLayananLocked,
            'my_entry'           => $myEntryFormatted,
            'layanans'           => $availableLayanans,
            'team_leaders'       => $teamLeaders,
            'shift_codes'        => array_keys($shiftCodesSeen),
            'nakers'             => $nakersList,
        ]);
    }

    /**
     * Unduh atau tampilkan file Jadwal Final.
     */
    public function file(Request $request, CutiFinalSchedule $finalSchedule): BinaryFileResponse|JsonResponse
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

        if (!$user->hasAnyRole(['Agent', 'Management', 'Non-CSO', 'TS', 'DC', 'SPV', 'Admin'])) {
            return response()->json(['message' => 'Anda tidak memiliki izin mengakses file Jadwal Final.'], 403);
        }

        if (!$finalSchedule->file_path || !Storage::disk('public')->exists($finalSchedule->file_path)) {
            return response()->json(['message' => 'File Jadwal Final tidak ditemukan di server.'], 404);
        }

        $fullPath = Storage::disk('public')->path($finalSchedule->file_path);
        $filename = str_replace('"', '', $finalSchedule->original_filename ?: 'jadwal-final.xlsx');
        $mimeType = $finalSchedule->mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');
        $forceDownload = $request->boolean('download', false);
        $isInline = !$forceDownload && (
            $request->boolean('inline', false)
            || str_ends_with(strtolower($filename), '.pdf')
            || str_starts_with(strtolower($mimeType), 'image/')
        );

        return response()->file($fullPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => ($isInline ? 'inline' : 'attachment') . '; filename="' . $filename . '"',
        ]);
    }

    /**
     * Hapus dokumen Jadwal Final (khusus DC / SPV / Admin).
     */
    public function destroy(Request $request, CutiFinalSchedule $finalSchedule): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json([
                'message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak menghapus Jadwal Final.',
            ], 403);
        }

        if ($finalSchedule->file_path && Storage::disk('public')->exists($finalSchedule->file_path)) {
            Storage::disk('public')->delete($finalSchedule->file_path);
        }

        $finalSchedule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Dokumen Jadwal Final berhasil dihapus.',
        ]);
    }
}
