<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiKuota;
use App\Models\CutiLabulEntry;
use App\Models\ReportPaTarget;
use App\Models\ReportPaUpload;
use App\Models\ReportPaUserTarget;
use App\Models\ReportPaValue;
use App\Models\User;
use App\Services\PaDigiliveImportService;
use App\Services\PaEmailImportService;
use App\Services\PaFormulaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportPaController extends Controller
{
    public function __construct(private PaFormulaService $formulaService)
    {
    }

    /**
     * Riwayat upload data tarikan per periode (khusus Admin, SPV, DC, Management).
     * - Role SPV dapat melihat semua riwayat upload dari akun/role manapun.
     * - Akun selain SPV hanya dapat melihat riwayat upload miliknya sendiri.
     */
    public function uploads(Request $request): JsonResponse
    {
        $tahun = (int) $request->query('tahun', now()->year);
        $bulan = (int) $request->query('bulan', now()->month);
        $user = $request->user();
        $isSpv = $user && method_exists($user, 'hasRole') && $user->hasRole('SPV');

        $source = (string) $request->query('source', 'file');
        $query = ReportPaUpload::query()
            ->with('uploader:id,name')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->orderByDesc('created_at');

        if ($source === 'paste') {
            $query->where('slot_key', 'like', 'paste_%');
        } elseif ($source === 'file') {
            $query->where('slot_key', 'not like', 'paste_%');
        }

        if (!$isSpv) {
            $query->where('uploaded_by', $user?->id);
        }

        $rows = $query->get()
            ->map(fn (ReportPaUpload $u) => [
                'id' => $u->id,
                'slot_key' => $u->slot_key,
                'tahun' => $u->tahun,
                'bulan' => $u->bulan,
                'original_filename' => $u->original_filename,
                'file_size' => $u->file_size,
                'status' => $u->status,
                'total_rows' => $u->total_rows,
                'matched_count' => $u->matched_count,
                'unmatched_count' => $u->unmatched_count,
                'saved_values_count' => $u->saved_values_count,
                'summary' => $u->summary_json,
                'uploaded_by_id' => $u->uploaded_by,
                'uploaded_by' => $u->uploader?->name ?? 'System',
                'can_delete' => $user !== null && $u->uploaded_by !== null && (int) $u->uploaded_by === (int) $user->id,
                'created_at' => $u->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'is_spv' => $isSpv,
            'data' => $rows,
        ]);
    }

    /**
     * Hapus riwayat upload data tarikan beserta nilai PA yang diimpor dari upload tersebut.
     * Hanya akun pengunggah asli yang diizinkan menghapus (SPV tidak dapat menghapus milik akun lain).
     */
    public function deleteUpload(Request $request, ReportPaUpload $upload): JsonResponse
    {
        $user = $request->user();
        if (!$user || $upload->uploaded_by === null || (int) $upload->uploaded_by !== (int) $user->id) {
            return response()->json([
                'message' => 'Hanya akun yang mengunggah dokumen ini yang dapat menghapus riwayat upload tersebut.',
            ], 403);
        }

        $filename = $upload->original_filename;
        $tahun = (int) $upload->tahun;
        $bulan = (int) $upload->bulan;
        $slotKey = (string) $upload->slot_key;
        $summary = is_array($upload->summary_json) ? $upload->summary_json : [];
        $matchedUserIds = collect($summary['matched_users'] ?? [])
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $deletedValuesCount = 0;
        $deletedTargetsCount = 0;

        \Illuminate\Support\Facades\DB::transaction(function () use (
            $upload,
            $slotKey,
            $tahun,
            $bulan,
            $matchedUserIds,
            &$deletedValuesCount,
            &$deletedTargetsCount
        ) {
            if ($slotKey === 'email' && count($matchedUserIds) > 0) {
                $emailCodes = [
                    'auxiliary',
                    'total_handling_email',
                    'read_time_email',
                ];

                $deletedValuesCount = ReportPaValue::query()
                    ->whereIn('user_id', $matchedUserIds)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->whereIn('indicator_code', $emailCodes)
                    ->delete();

                $deletedTargetsCount = ReportPaUserTarget::query()
                    ->whereIn('user_id', $matchedUserIds)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where('indicator_code', 'total_handling_email')
                    ->delete();
            } elseif ($slotKey === 'digilive' && count($matchedUserIds) > 0) {
                $digiliveCodes = [
                    'art_chat',
                    'total_handling_chat',
                ];

                $deletedValuesCount = ReportPaValue::query()
                    ->whereIn('user_id', $matchedUserIds)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->whereIn('indicator_code', $digiliveCodes)
                    ->delete();
            } elseif (str_starts_with($slotKey, 'paste_')) {
                $lockedCodes = ['kehadiran', 'ketepatan_hadir'];
                foreach (($summary['matched_users'] ?? []) as $mu) {
                    $uid = isset($mu['user_id']) ? (int) $mu['user_id'] : 0;
                    if ($uid <= 0) {
                        continue;
                    }
                    $codes = array_values(array_filter(
                        is_array($mu['saved_codes'] ?? null) ? $mu['saved_codes'] : [],
                        fn ($c) => is_string($c) && !in_array($c, $lockedCodes, true)
                    ));
                    $q = ReportPaValue::query()
                        ->where('user_id', $uid)
                        ->where('tahun', $tahun)
                        ->where('bulan', $bulan)
                        ->whereNotIn('indicator_code', $lockedCodes);
                    if (count($codes) > 0) {
                        $q->whereIn('indicator_code', $codes);
                    }
                    $deletedValuesCount += $q->delete();
                }
            }

            $upload->delete();
        });

        $msg = "Riwayat upload \"{$filename}\" berhasil dihapus";
        if ($deletedValuesCount > 0) {
            $msg .= " beserta {$deletedValuesCount} nilai PA pada Report All PA.";
        } else {
            $msg .= '.';
        }

        return response()->json([
            'message' => $msg,
            'deleted_values_count' => $deletedValuesCount,
            'deleted_targets_count' => $deletedTargetsCount,
        ]);
    }

    /**
     * Preview (dry-run) file data tarikan Excel/CSV sebelum disimpan ke database.
     */
    public function previewUpload(
        Request $request,
        PaEmailImportService $emailImporter,
        PaDigiliveImportService $digiliveImporter
    ): JsonResponse {
        $validated = $request->validate([
            'slot_key' => ['required', 'string', 'in:inbound,outbound,back_office,email,digilive,qa,kepatuhan'],
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
        ]);

        $slotKey = (string) $validated['slot_key'];
        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $file = $request->file('file');

        $importer = match ($slotKey) {
            'email' => $emailImporter,
            'digilive' => $digiliveImporter,
            default => null,
        };

        if (!$importer) {
            return response()->json([
                'message' => "Parser upload untuk layanan \"{$slotKey}\" belum dihubungkan. Saat ini yang aktif: Email, Digilive Chat.",
            ], 422);
        }

        try {
            $preview = $importer->preview(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (int) $file->getSize(),
                $tahun,
                $bulan
            );
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Gagal membaca file: ' . $e->getMessage(),
            ], 422);
        }

        $msg = "Ditemukan {$preview['matched_count']} agent ({$preview['saved_values_count']} nilai indikator) siap diunggah.";
        if (!empty($preview['has_service_mismatch'])) {
            $msg = 'terdapat data yang tidak sesuai dengan layanan upload';
        } elseif (!empty($preview['has_duplicates'])) {
            $msg = 'terdapat nilai yang sama pada agent dibulan ini, hapus data sebelumnya';
        }

        return response()->json([
            'message' => $msg,
            'preview' => $preview,
        ]);
    }

    /**
     * Upload & parse file data tarikan Excel/CSV ke Report PA (khusus Admin, SPV, DC, Management).
     */
    public function upload(
        Request $request,
        PaEmailImportService $emailImporter,
        PaDigiliveImportService $digiliveImporter
    ): JsonResponse {
        $validated = $request->validate([
            'slot_key' => ['required', 'string', 'in:inbound,outbound,back_office,email,digilive,qa,kepatuhan'],
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
        ]);

        $slotKey = (string) $validated['slot_key'];
        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $file = $request->file('file');
        $actorId = $request->user()?->id;

        $importer = match ($slotKey) {
            'email' => $emailImporter,
            'digilive' => $digiliveImporter,
            default => null,
        };

        if (!$importer) {
            return response()->json([
                'message' => "Parser upload untuk layanan \"{$slotKey}\" belum dihubungkan. Saat ini yang aktif: Email, Digilive Chat.",
            ], 422);
        }

        try {
            $previewCheck = $importer->preview(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (int) $file->getSize(),
                $tahun,
                $bulan
            );

            if (!empty($previewCheck['has_service_mismatch'])) {
                return response()->json([
                    'message' => 'terdapat data yang tidak sesuai dengan layanan upload',
                    'preview' => $previewCheck,
                ], 422);
            }

            if (!empty($previewCheck['has_duplicates'])) {
                return response()->json([
                    'message' => 'terdapat nilai yang sama pada agent dibulan ini, hapus data sebelumnya',
                    'preview' => $previewCheck,
                ], 409);
            }

            $result = $importer->import(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (int) $file->getSize(),
                $tahun,
                $bulan,
                $actorId
            );
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Gagal memproses file: ' . $e->getMessage(),
            ], 422);
        }

        /** @var ReportPaUpload $upload */
        $upload = $result['upload'];
        $summary = $result['summary'];

        $msg = "Berhasil mengimpor {$upload->matched_count} agent ({$upload->saved_values_count} nilai indikator)";
        if ($upload->unmatched_count > 0) {
            $msg .= ", {$upload->unmatched_count} nama tidak cocok di master akun.";
        } else {
            $msg .= '.';
        }

        return response()->json([
            'message' => $msg,
            'upload' => [
                'id' => $upload->id,
                'slot_key' => $upload->slot_key,
                'tahun' => $upload->tahun,
                'bulan' => $upload->bulan,
                'original_filename' => $upload->original_filename,
                'file_size' => $upload->file_size,
                'status' => $upload->status,
                'total_rows' => $upload->total_rows,
                'matched_count' => $upload->matched_count,
                'unmatched_count' => $upload->unmatched_count,
                'saved_values_count' => $upload->saved_values_count,
                'summary' => $summary,
                'uploaded_by_id' => $actorId,
                'uploaded_by' => $request->user()?->name ?? 'System',
                'can_delete' => $actorId !== null,
                'created_at' => $upload->created_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Ambil daftar agent di bawah Team Leader (& opsional Layanan) beserta nilai PA saat ini
     * untuk kebutuhan tab Edit PA pada halaman Setting PA.
     */
    public function teamValues(Request $request): JsonResponse
    {
        $tahun = (int) $request->query('tahun', now()->year);
        $bulan = (int) $request->query('bulan', now()->month);
        $teamLeader = trim((string) $request->query('team_leader', ''));
        $layananFilter = trim((string) $request->query('layanan', ''));

        if ($teamLeader === '') {
            return response()->json([
                'period' => ['tahun' => $tahun, 'bulan' => $bulan],
                'template_key' => null,
                'indicators' => [],
                'agents' => [],
            ]);
        }

        $kuotaMap = CutiKuota::query()
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('user_id');

        $labulEntries = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get();
        $labulByUserId = $labulEntries->whereNotNull('user_id')->groupBy('user_id');
        $labulByNormName = $labulEntries->groupBy(fn ($e) => $this->normalizeName($e->norm_nama ?: $e->nama));

        $users = User::query()
            ->orderBy('name')
            ->get();

        $matchedUsers = [];
        $templateKey = null;

        foreach ($users as $user) {
            $emailLower = strtolower(trim((string) $user->email));
            if (str_ends_with($emailLower, '@example.com') || $emailLower === 'agent@ts.internal') {
                continue;
            }
            $kuota = $kuotaMap->get($user->id);
            if ($user->isResignedForPeriod($tahun, $bulan) || ($kuota && $kuota->isResignedForPeriod($tahun, $bulan))) {
                continue;
            }

            $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
            if (strcasecmp($userTl, $teamLeader) !== 0) {
                continue;
            }

            $userLayanan = $this->resolveUserLayanan($user, $kuota, null);
            if ($userLayanan === '') {
                continue;
            }
            if ($layananFilter !== '' && strcasecmp($userLayanan, $layananFilter) !== 0) {
                continue;
            }

            if ($templateKey === null) {
                $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);
            }

            $matchedUsers[] = [
                'user' => $user,
                'layanan' => $userLayanan,
                'team_leader' => $userTl,
                'kuota' => $kuota,
            ];
        }

        $resolvedKey = $templateKey ?: 'digilive';
        $catalog = $this->formulaService->getTemplateCatalog();
        $template = $catalog[$resolvedKey] ?? $catalog['digilive'];

        $indicators = [];
        foreach ($template['sections'] as $section) {
            foreach ($section['items'] as $item) {
                if (in_array($item['code'], ['kehadiran', 'ketepatan_hadir'], true)) {
                    continue;
                }
                $indicators[] = [
                    'code' => $item['code'],
                    'label' => $item['indikator'],
                    'satuan' => $item['satuan'],
                    'polaritas' => $item['polaritas'],
                    'target' => (float) $item['target'],
                    'bobot' => (float) $item['bobot'],
                ];
            }
        }

        $userIds = array_map(fn ($m) => $m['user']->id, $matchedUsers);
        $paValuesByUser = ReportPaValue::query()
            ->whereIn('user_id', $userIds)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('user_id');

        $agents = [];
        foreach ($matchedUsers as $m) {
            $u = $m['user'];
            $normName = $this->normalizeName($u->name);
            $candidateLabuls = $labulByUserId->get($u->id) ?? $labulByNormName->get($normName) ?? collect();
            $labul = $this->pickBestLabulEntry($candidateLabuls, $m['layanan']);

            $values = [];
            foreach ($indicators as $ind) {
                $values[$ind['code']] = null;
            }
            if ($uVals = $paValuesByUser->get($u->id)) {
                foreach ($uVals as $pv) {
                    if (array_key_exists($pv->indicator_code, $values)) {
                        $values[$pv->indicator_code] = $pv->value_numeric !== null ? (float) $pv->value_numeric : null;
                    }
                }
            }

            $agents[] = [
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'layanan' => $m['layanan'],
                'team_leader' => $m['team_leader'],
                'kehadiran_pct' => $labul ? (float) $labul->kehadiran_pct : null,
                'ketepatan_hadir_pct' => $labul ? (float) $labul->ketepatan_hadir_pct : null,
                'values' => $values,
            ];
        }

        return response()->json([
            'period' => ['tahun' => $tahun, 'bulan' => $bulan],
            'template_key' => $resolvedKey,
            'template_label' => $template['label'],
            'indicators' => $indicators,
            'agents' => $agents,
        ]);
    }

    /**
     * Simpan massal nilai PA dari Upload Alternatif (Copy-Paste) maupun tab Edit PA (Setting PA).
     * Indikator 'kehadiran' dan 'ketepatan_hadir' selalu dikunci (otomatis dari Labul).
     */
    public function savePasteValues(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.user_id' => ['required', 'integer', 'exists:users,id'],
            'rows.*.values' => ['required', 'array'],
            'clear_empty' => ['nullable', 'boolean'],
            'reject_existing' => ['nullable', 'boolean'],
            'record_history' => ['nullable', 'boolean'],
            'team_leader' => ['nullable', 'string', 'max:160'],
            'layanan' => ['nullable', 'string', 'max:160'],
            'template_key' => ['nullable', 'string', 'max:32'],
        ]);

        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $clearEmpty = (bool) ($validated['clear_empty'] ?? false);
        $rejectExisting = (bool) ($validated['reject_existing'] ?? false);
        $recordHistory = (bool) ($validated['record_history'] ?? false);
        $historyTl = trim((string) ($validated['team_leader'] ?? ''));
        $historyLayanan = trim((string) ($validated['layanan'] ?? ''));
        $historyTplKey = trim((string) ($validated['template_key'] ?? ''));
        $actorId = $request->user()?->id;
        $lockedCodes = ['kehadiran', 'ketepatan_hadir'];

        $catalog = $this->formulaService->getTemplateCatalog();
        $userIds = array_unique(array_map(fn ($r) => (int) $r['user_id'], $validated['rows']));

        if ($rejectExisting && count($userIds) > 0) {
            $existingUserIds = ReportPaValue::query()
                ->whereIn('user_id', $userIds)
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->whereNotIn('indicator_code', $lockedCodes)
                ->whereNotNull('value_numeric')
                ->pluck('user_id')
                ->unique()
                ->values()
                ->all();

            if (count($existingUserIds) > 0) {
                return response()->json([
                    'message' => 'data agent sudah terdapat nilai, edit PA pada menu setting PA',
                    'existing_user_ids' => $existingUserIds,
                ], 409);
            }
        }
        $usersMap = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $kuotaMap = CutiKuota::query()
            ->whereIn('user_id', $userIds)
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('user_id');

        $savedAgentsCount = 0;
        $savedValuesCount = 0;
        $deletedValuesCount = 0;
        $historyMatchedUsers = [];
        $resolvedHistoryTplKey = $historyTplKey;

        \Illuminate\Support\Facades\DB::transaction(function () use (
            $validated,
            $usersMap,
            $kuotaMap,
            $catalog,
            $lockedCodes,
            $tahun,
            $bulan,
            $clearEmpty,
            $recordHistory,
            $actorId,
            &$savedAgentsCount,
            &$savedValuesCount,
            &$deletedValuesCount,
            &$historyMatchedUsers,
            &$resolvedHistoryTplKey
        ) {
            foreach ($validated['rows'] as $row) {
                $userId = (int) $row['user_id'];
                $user = $usersMap->get($userId);
                if (!$user) {
                    continue;
                }

                $kuota = $kuotaMap->get($userId);
                $userLayanan = $this->resolveUserLayanan($user, $kuota, null);
                $tplKey = $this->formulaService->resolveTemplateKey($userLayanan);
                if ($resolvedHistoryTplKey === '') {
                    $resolvedHistoryTplKey = $tplKey;
                }
                $template = $catalog[$tplKey] ?? $catalog['digilive'];

                $allowedCodes = [];
                foreach ($template['sections'] as $section) {
                    foreach ($section['items'] as $item) {
                        if (!in_array($item['code'], $lockedCodes, true)) {
                            $allowedCodes[$item['code']] = $item;
                        }
                    }
                }

                $agentTouched = false;
                $savedCodesForAgent = [];
                $savedValsForAgent = [];
                foreach ($row['values'] as $code => $rawVal) {
                    if (!isset($allowedCodes[$code])) {
                        continue;
                    }

                    $trimmed = is_string($rawVal) ? trim($rawVal) : $rawVal;
                    if ($trimmed === null || $trimmed === '' || $trimmed === '-') {
                        if ($clearEmpty) {
                            $deleted = ReportPaValue::query()
                                ->where('user_id', $userId)
                                ->where('tahun', $tahun)
                                ->where('bulan', $bulan)
                                ->where('indicator_code', $code)
                                ->delete();
                            if ($deleted > 0) {
                                $deletedValuesCount += $deleted;
                                $agentTouched = true;
                            }
                        }
                        continue;
                    }

                    if (is_string($trimmed) && in_array(strtoupper($trimmed), ['N/A', 'NA'], true)) {
                        continue;
                    }

                    $numVal = $this->parsePaNumeric($trimmed);
                    if ($numVal === null || $numVal < 0) {
                        continue;
                    }

                    ReportPaValue::updateOrCreate(
                        [
                            'user_id' => $userId,
                            'tahun' => $tahun,
                            'bulan' => $bulan,
                            'indicator_code' => $code,
                        ],
                        [
                            'value_numeric' => $numVal,
                            'value_text' => null,
                            'updated_by' => $actorId,
                        ]
                    );
                    $savedValuesCount++;
                    $savedCodesForAgent[] = $code;
                    $savedValsForAgent[$code] = $numVal;
                    $agentTouched = true;
                }

                if ($agentTouched) {
                    $savedAgentsCount++;

                    if ($recordHistory && count($savedCodesForAgent) > 0) {
                        $normName = $this->normalizeName($user->name);
                        $labul = CutiLabulEntry::query()
                            ->where('tahun', $tahun)
                            ->where('bulan', $bulan)
                            ->where(function ($q) use ($userId, $normName) {
                                $q->where('user_id', $userId)
                                    ->orWhere('norm_nama', $normName);
                            })
                            ->first();

                        $allValues = ReportPaValue::query()
                            ->where('user_id', $userId)
                            ->where('tahun', $tahun)
                            ->where('bulan', $bulan)
                            ->pluck('value_numeric', 'indicator_code')
                            ->map(fn ($v) => (float) $v)
                            ->all();

                        if ($labul) {
                            $allValues['kehadiran'] = (float) $labul->kehadiran_pct;
                            $allValues['ketepatan_hadir'] = (float) $labul->ketepatan_hadir_pct;
                        }

                        $svcTargets = ReportPaTarget::query()
                            ->where('template_key', $tplKey)
                            ->where('tahun', $tahun)
                            ->where('bulan', $bulan)
                            ->pluck('target_value', 'indicator_code')
                            ->map(fn ($v) => (float) $v)
                            ->all();
                        $usrTargets = ReportPaUserTarget::query()
                            ->where('user_id', $userId)
                            ->where('tahun', $tahun)
                            ->where('bulan', $bulan)
                            ->pluck('target_value', 'indicator_code')
                            ->map(fn ($v) => (float) $v)
                            ->all();
                        $effectiveTargets = array_merge($svcTargets, $usrTargets);

                        $paTable = $this->formulaService->buildPaTable($tplKey, $allValues, [], $effectiveTargets);

                        $historyMatchedUsers[] = [
                            'user_id' => $userId,
                            'name' => $user->name,
                            'layanan' => $userLayanan,
                            'team_leader' => trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? ''))),
                            'saved_values_count' => count($savedCodesForAgent),
                            'saved_codes' => $savedCodesForAgent,
                            'values' => $savedValsForAgent,
                            'nilai_antara' => $paTable['totals']['nilai_antara'],
                            'nilai_batas_bawah' => $paTable['totals']['nilai_batas_bawah'],
                        ];
                    }
                }
            }
        });

        $createdUpload = null;
        if ($recordHistory && count($historyMatchedUsers) > 0) {
            $slotTpl = $resolvedHistoryTplKey !== '' ? $resolvedHistoryTplKey : 'digilive';
            $slotKey = 'paste_' . $slotTpl;
            $labelTitle = $historyTl !== ''
                ? "Copy-Paste • {$historyTl}" . ($historyLayanan !== '' ? " ({$historyLayanan})" : '')
                : 'Copy-Paste Manual' . ($historyLayanan !== '' ? " ({$historyLayanan})" : '');

            $tplDef = $catalog[$slotTpl] ?? null;
            $indicatorLabels = [];
            if ($tplDef) {
                foreach ($tplDef['sections'] as $section) {
                    foreach ($section['items'] as $item) {
                        if (!in_array($item['code'], $lockedCodes, true)) {
                            $indicatorLabels[$item['code']] = $item['indikator'];
                        }
                    }
                }
            }

            $createdUpload = ReportPaUpload::create([
                'slot_key' => $slotKey,
                'tahun' => $tahun,
                'bulan' => $bulan,
                'original_filename' => $labelTitle,
                'file_size' => 0,
                'status' => 'completed',
                'total_rows' => count($validated['rows']),
                'matched_count' => count($historyMatchedUsers),
                'unmatched_count' => max(0, count($validated['rows']) - count($historyMatchedUsers)),
                'saved_values_count' => $savedValuesCount,
                'summary_json' => [
                    'source_type' => 'paste',
                    'team_leader' => $historyTl,
                    'layanan' => $historyLayanan,
                    'template_key' => $slotTpl,
                    'indicator_labels' => $indicatorLabels,
                    'matched_users' => $historyMatchedUsers,
                    'unmatched_names' => [],
                ],
                'uploaded_by' => $actorId,
            ]);
        }

        $msg = "Berhasil menyimpan {$savedValuesCount} nilai PA untuk {$savedAgentsCount} agent.";
        if ($deletedValuesCount > 0) {
            $msg .= " ({$deletedValuesCount} nilai dikosongkan.)";
        }

        return response()->json([
            'message' => $msg,
            'saved_agents_count' => $savedAgentsCount,
            'saved_values_count' => $savedValuesCount,
            'deleted_values_count' => $deletedValuesCount,
            'upload_id' => $createdUpload?->id,
        ]);
    }

    private function parsePaNumeric(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $s = str_replace(['%', ' '], '', trim($raw));
        if ($s === '') {
            return null;
        }
        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');
        if ($hasComma && $hasDot) {
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $s = str_replace(',', '.', str_replace('.', '', $s));
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif ($hasComma) {
            if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $s)) {
                $s = str_replace(',', '', $s);
            } else {
                $s = str_replace(',', '.', $s);
            }
        }
        return is_numeric($s) ? (float) $s : null;
    }

    /**
     * Daftar rumus & template PA per layanan (untuk referensi & data import).
     */
    public function templates(): JsonResponse
    {
        return response()->json([
            'target_pa' => PaFormulaService::TARGET_PA_TOTAL,
            'templates' => $this->formulaService->getTemplateCatalog(),
        ]);
    }
    /**
     * Profile PA untuk akun yang sedang login (semua role).
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        return response()->json($this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods));
    }

    /**
     * Profile PA untuk akun user lain (khusus Admin, SPV, DC, Management).
     */
    public function show(Request $request, User $user): JsonResponse
    {
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        return response()->json($this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods));
    }

    /**
     * Simpan perubahan manual nilai kolom Realisasi per indikator (khusus Admin, SPV, DC, Management).
     * Indikator 'kehadiran' dan 'ketepatan_hadir' tidak dapat diubah karena bersumber dari Labul.
     */
    public function updateValues(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'values' => ['required', 'array'],
        ]);

        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $incomingValues = $validated['values'];
        $actorId = $request->user()?->id;

        // Tentukan indikator valid sesuai template layanan user
        $kuota = CutiKuota::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->first();
        $userLayanan = $this->resolveUserLayanan($user, $kuota, null);
        $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);
        $catalog = $this->formulaService->getTemplateCatalog();
        $template = $catalog[$templateKey] ?? $catalog['digilive'];

        $allowedDefs = [];
        foreach ($template['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $allowedDefs[$item['code']] = $item;
            }
        }

        $lockedCodes = ['kehadiran', 'ketepatan_hadir'];
        $savedCount = 0;

        foreach ($incomingValues as $code => $rawVal) {
            if (!isset($allowedDefs[$code]) || in_array($code, $lockedCodes, true)) {
                continue;
            }

            $def = $allowedDefs[$code];
            $allowNa = (bool) ($def['na_equals_bobot'] ?? false);

            $trimmed = is_string($rawVal) ? trim($rawVal) : $rawVal;
            if ($trimmed === null || $trimmed === '') {
                ReportPaValue::query()
                    ->where('user_id', $user->id)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where('indicator_code', $code)
                    ->delete();
                continue;
            }

            if (is_string($trimmed) && in_array(strtoupper($trimmed), ['N/A', 'NA'], true)) {
                return response()->json([
                    'message' => "Indikator \"{$def['indikator']}\" menggunakan angka (default 0 untuk Pembinaan).",
                ], 422);
            }

            // Normalisasi format angka Indonesia (koma -> titik, buang simbol %)
            $normalized = is_string($trimmed)
                ? str_replace(['%', ' '], '', str_replace(',', '.', $trimmed))
                : $trimmed;

            if (!is_numeric($normalized)) {
                return response()->json([
                    'message' => "Nilai untuk \"{$def['indikator']}\" harus berupa angka yang valid.",
                ], 422);
            }

            $numVal = (float) $normalized;
            if ($numVal < 0) {
                return response()->json([
                    'message' => "Nilai untuk \"{$def['indikator']}\" tidak boleh negatif.",
                ], 422);
            }

            ReportPaValue::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'tahun' => $tahun,
                    'bulan' => $bulan,
                    'indicator_code' => $code,
                ],
                [
                    'value_numeric' => $numVal,
                    'value_text' => null,
                    'updated_by' => $actorId,
                ]
            );
            $savedCount++;
        }

        [, , $availablePeriods] = $this->resolvePeriod($request);

        return response()->json([
            'message' => 'Realisasi PA berhasil disimpan.',
            'saved_count' => $savedCount,
            'profile' => $this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods),
        ]);
    }

    /**
     * Data konfigurasi Setting PA (target per layanan & override per akun naker) untuk periode terpilih.
     */
    public function settings(Request $request): JsonResponse
    {
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        $serviceOverrides = ReportPaTarget::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('template_key');

        $kuotaMap = CutiKuota::query()
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('user_id');

        $users = User::query()
            ->orderBy('name')
            ->get();

        $serviceCounts = [
            'digilive' => 0,
            'inbound' => 0,
            'outbound' => 0,
            'back_office' => 0,
            'email' => 0,
        ];

        $selectableUsers = [];
        foreach ($users as $user) {
            $emailLower = strtolower(trim((string) $user->email));
            $kuota = $kuotaMap->get($user->id);
            $layanan = $this->resolveUserLayanan($user, $kuota, null);

            if (
                str_ends_with($emailLower, '@example.com')
                || $emailLower === 'agent@ts.internal'
                || $layanan === ''
            ) {
                continue;
            }

            if ($user->isResignedForPeriod($tahun, $bulan) || ($kuota && $kuota->isResignedForPeriod($tahun, $bulan))) {
                continue;
            }

            $tplKey = $this->formulaService->resolveTemplateKey($layanan);
            if (isset($serviceCounts[$tplKey])) {
                $serviceCounts[$tplKey]++;
            }

            $selectableUsers[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'layanan' => $layanan,
                'team_leader' => trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? ''))) ?: null,
                'template_key' => $tplKey,
            ];
        }

        $catalog = $this->formulaService->getTemplateCatalog();
        $orderedKeys = ['digilive', 'inbound', 'outbound', 'back_office', 'email'];
        $servicesPayload = [];

        foreach ($orderedKeys as $tplKey) {
            $tpl = $catalog[$tplKey] ?? null;
            if (!$tpl) continue;

            $overridesMap = ($serviceOverrides->get($tplKey) ?? collect())
                ->pluck('target_value', 'indicator_code')
                ->map(fn ($v) => (float) $v)
                ->all();

            $indicators = array_map(function (array $def) use ($overridesMap) {
                $code = $def['code'];
                $hasOverride = array_key_exists($code, $overridesMap);
                return [
                    'code' => $code,
                    'no' => (int) $def['no'],
                    'indikator' => $def['indikator'],
                    'satuan' => $def['satuan'],
                    'polaritas' => $def['polaritas'],
                    'bobot' => (float) $def['bobot'],
                    'default_target' => (float) $def['target'],
                    'override_target' => $hasOverride ? $overridesMap[$code] : null,
                    'effective_target' => $hasOverride ? $overridesMap[$code] : (float) $def['target'],
                    'has_override' => $hasOverride,
                ];
            }, $this->formulaService->getEditableTargetDefinitions($tplKey));

            $servicesPayload[] = [
                'key' => $tplKey,
                'label' => $tpl['label'],
                'naker_count' => $serviceCounts[$tplKey] ?? 0,
                'indicators' => $indicators,
            ];
        }

        // Ambil daftar akun naker yang memiliki override target khusus pada periode ini
        $userOverridesRaw = ReportPaUserTarget::query()
            ->with('user')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('user_id');

        $userOverrides = [];
        foreach ($userOverridesRaw as $uid => $items) {
            $u = $items->first()?->user;
            if (!$u) continue;
            $kuota = $kuotaMap->get($u->id);
            $layanan = $this->resolveUserLayanan($u, $kuota, null);
            $tplKey = $this->formulaService->resolveTemplateKey($layanan);
            $defs = collect($this->formulaService->getEditableTargetDefinitions($tplKey))->keyBy('code');

            $targets = [];
            foreach ($items as $it) {
                $def = $defs->get($it->indicator_code);
                $targets[] = [
                    'code' => $it->indicator_code,
                    'indikator' => $def['indikator'] ?? $it->indicator_code,
                    'satuan' => $def['satuan'] ?? 'Satuan',
                    'target_value' => (float) $it->target_value,
                    'default_target' => $def ? (float) $def['target'] : null,
                ];
            }

            $userOverrides[] = [
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'layanan' => $layanan ?: null,
                'team_leader' => trim((string) ($u->team_leader ?: ($kuota?->team_leader ?? ''))) ?: null,
                'template_key' => $tplKey,
                'template_label' => $catalog[$tplKey]['label'] ?? $tplKey,
                'targets' => $targets,
            ];
        }

        usort($userOverrides, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return response()->json([
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'available_periods' => $availablePeriods,
            'services' => $servicesPayload,
            'user_overrides' => $userOverrides,
            'users' => $selectableUsers,
        ]);
    }

    /**
     * Simpan override manual kolom TARGET per layanan & periode (khusus Admin, SPV, DC, Management).
     */
    public function updateTargets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'template_key' => ['required', 'string', 'in:digilive,email,back_office,outbound,inbound'],
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'targets' => ['required', 'array'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $templateKey = (string) $validated['template_key'];
        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $actorId = $request->user()?->id;
        $allowedCodes = $this->formulaService->getEditableTargetCodes($templateKey);

        $savedCount = 0;
        foreach ($validated['targets'] as $code => $rawVal) {
            if (!in_array($code, $allowedCodes, true)) {
                continue;
            }

            $trimmed = is_string($rawVal) ? trim($rawVal) : $rawVal;
            if ($trimmed === null || $trimmed === '') {
                ReportPaTarget::query()
                    ->where('template_key', $templateKey)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where('indicator_code', $code)
                    ->delete();
                continue;
            }

            $normalized = is_string($trimmed)
                ? str_replace(['%', ' '], '', str_replace(',', '.', $trimmed))
                : $trimmed;

            if (!is_numeric($normalized) || (float) $normalized <= 0) {
                return response()->json([
                    'message' => 'Nilai target harus berupa angka lebih besar dari 0.',
                ], 422);
            }

            ReportPaTarget::updateOrCreate(
                [
                    'template_key' => $templateKey,
                    'tahun' => $tahun,
                    'bulan' => $bulan,
                    'indicator_code' => $code,
                ],
                [
                    'target_value' => (float) $normalized,
                    'updated_by' => $actorId,
                ]
            );
            $savedCount++;
        }

        $profile = null;
        if (!empty($validated['user_id'])) {
            $user = User::find($validated['user_id']);
            if ($user) {
                [, , $availablePeriods] = $this->resolvePeriod($request);
                $profile = $this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods);
            }
        }

        return response()->json([
            'message' => 'Target PA layanan berhasil disimpan dan otomatis berlaku untuk seluruh naker pada layanan ini.',
            'saved_count' => $savedCount,
            'profile' => $profile,
        ]);
    }

    /**
     * Simpan override manual TARGET khusus untuk 1 akun naker & periode (mengalahkan target layanan).
     */
    public function updateUserTargets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'targets' => ['required', 'array'],
        ]);

        $user = User::findOrFail((int) $validated['user_id']);
        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $actorId = $request->user()?->id;

        $kuota = CutiKuota::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->first();
        $layanan = $this->resolveUserLayanan($user, $kuota, null);
        $templateKey = $this->formulaService->resolveTemplateKey($layanan);
        $allowedCodes = $this->formulaService->getEditableTargetCodes($templateKey);

        $savedCount = 0;
        foreach ($validated['targets'] as $code => $rawVal) {
            if (!in_array($code, $allowedCodes, true)) {
                continue;
            }

            $trimmed = is_string($rawVal) ? trim($rawVal) : $rawVal;
            if ($trimmed === null || $trimmed === '') {
                ReportPaUserTarget::query()
                    ->where('user_id', $user->id)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where('indicator_code', $code)
                    ->delete();
                continue;
            }

            $normalized = is_string($trimmed)
                ? str_replace(['%', ' '], '', str_replace(',', '.', $trimmed))
                : $trimmed;

            if (!is_numeric($normalized) || (float) $normalized <= 0) {
                return response()->json([
                    'message' => 'Nilai target harus berupa angka lebih besar dari 0.',
                ], 422);
            }

            ReportPaUserTarget::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'tahun' => $tahun,
                    'bulan' => $bulan,
                    'indicator_code' => $code,
                ],
                [
                    'target_value' => (float) $normalized,
                    'updated_by' => $actorId,
                ]
            );
            $savedCount++;
        }

        return response()->json([
            'message' => "Target khusus untuk {$user->name} berhasil disimpan.",
            'saved_count' => $savedCount,
        ]);
    }

    /**
     * Hapus semua override target khusus 1 akun naker pada periode tertentu (kembali ikut target layanan).
     */
    public function deleteUserTargets(Request $request, User $user): JsonResponse
    {
        $tahun = (int) $request->query('tahun', now()->year);
        $bulan = (int) $request->query('bulan', now()->month);

        ReportPaUserTarget::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->delete();

        return response()->json([
            'message' => "Target khusus untuk {$user->name} telah direset mengikuti setting layanan.",
        ]);
    }

    /**
     * Daftar seluruh naker untuk pencarian & monitoring Report All PA
     * (khusus Admin, SPV, DC, Management).
     */
    public function all(Request $request): JsonResponse
    {
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        $search = trim((string) $request->query('search', ''));
        $teamLeader = trim((string) $request->query('team_leader', ''));
        $layanan = trim((string) $request->query('layanan', ''));

        $kuotaMap = CutiKuota::query()
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('user_id');

        $labulEntries = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get();

        $labulByUserId = $labulEntries->whereNotNull('user_id')->groupBy('user_id');
        $labulByNormName = $labulEntries->groupBy(fn ($e) => $this->normalizeName($e->norm_nama ?: $e->nama));

        $paValuesByUser = ReportPaValue::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('user_id');

        $serviceTargetsByTemplate = ReportPaTarget::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('template_key');

        $userTargetsByUser = ReportPaUserTarget::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get()
            ->groupBy('user_id');

        $serviceOrder = [
            'digilive' => 'Digilive',
            'back_office' => 'Back Office',
            'outbound' => 'Outbound',
            'inbound' => 'Inbound',
            'email' => 'Email',
        ];
        $serviceBuckets = [];
        foreach ($serviceOrder as $sKey => $sLabel) {
            $serviceBuckets[$sKey] = [
                'key' => $sKey,
                'label' => $sLabel,
                'total_naker' => 0,
                'scored_naker' => 0,
                'sum_pa_batas' => 0.0,
                'sum_pa_antara' => 0.0,
            ];
        }

        $users = User::query()
            ->with('roles')
            ->orderBy('name')
            ->get();

        $rows = [];
        $teamLeaderSet = [];
        $layananSet = [];
        $matchedLabulIds = [];

        foreach ($users as $user) {
            $kuota = $kuotaMap->get($user->id);

            // Jika naker sudah resign pada bulan sebelumnya, tiadakan dari Report All PA bulan berikutnya
            if (
                $user->isResignedForPeriod($tahun, $bulan)
                || ($kuota && $kuota->isResignedForPeriod($tahun, $bulan))
            ) {
                continue;
            }

            $normName = $this->normalizeName($user->name);
            $userMasterLayanan = trim((string) ($user->jabatan ?: ($kuota?->layanan ?? '')));
            $candidateLabuls = $labulByUserId->get($user->id) ?? $labulByNormName->get($normName) ?? collect();
            $labul = $this->pickBestLabulEntry($candidateLabuls, $userMasterLayanan);

            $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
            $userLayanan = $this->resolveUserLayanan($user, $kuota, $labul);
            $userSite = trim((string) ($kuota?->site ?: ($labul?->site ?? 'SMG')));
            $userEmailLower = strtolower(trim((string) $user->email));
            $userJabatan = trim((string) ($user->jabatan ?? ''));

            // Kecualikan akun dummy / support / sistem (tanpa layanan atau email placeholder)
            if (
                str_ends_with($userEmailLower, '@example.com')
                || $userEmailLower === 'agent@ts.internal'
                || ($userLayanan === '' && $userJabatan === '' && !$labul)
            ) {
                continue;
            }

            if ($labul) {
                foreach ($candidateLabuls as $cEntry) {
                    $matchedLabulIds[$cEntry->id] = true;
                }
            }

            if ($userTl !== '') {
                $teamLeaderSet[$userTl] = true;
            }
            if ($userLayanan !== '') {
                $layananSet[$userLayanan] = true;
            }

            // Hitung ringkasan PA agent (Produktivitas, Kinerja Layanan, Total PA) untuk tabel & dashboard layanan
            $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);
            $valuesByCode = [];
            if ($labul) {
                $valuesByCode['kehadiran'] = (float) $labul->kehadiran_pct;
                $valuesByCode['ketepatan_hadir'] = (float) $labul->ketepatan_hadir_pct;
            }
            $uPaValues = $paValuesByUser->get($user->id);
            $hasNonLabulValue = false;
            if ($uPaValues) {
                foreach ($uPaValues as $pv) {
                    if ($pv->value_numeric !== null) {
                        $valuesByCode[$pv->indicator_code] = (float) $pv->value_numeric;
                        $hasNonLabulValue = true;
                    }
                }
            }

            $effectiveTargets = [];
            if ($svcTargets = $serviceTargetsByTemplate->get($templateKey)) {
                foreach ($svcTargets as $st) {
                    $effectiveTargets[$st->indicator_code] = (float) $st->target_value;
                }
            }
            if ($uTargets = $userTargetsByUser->get($user->id)) {
                foreach ($uTargets as $ut) {
                    $effectiveTargets[$ut->indicator_code] = (float) $ut->target_value;
                }
            }

            $paTable = $this->formulaService->buildPaTable($templateKey, $valuesByCode, [], $effectiveTargets);
            $prodSection = null;
            $kinerjaSection = null;
            foreach ($paTable['sections'] as $sec) {
                if ($sec['key'] === 'produktivitas') {
                    $prodSection = $sec;
                } elseif ($sec['key'] === 'kinerja_layanan') {
                    $kinerjaSection = $sec;
                }
            }
            $paProdPct = ($prodSection && $prodSection['filled_count'] > 0) ? $prodSection['subtotal_nilai_batas_bawah'] : null;
            $paKinerjaPct = ($kinerjaSection && $kinerjaSection['filled_count'] > 0) ? $kinerjaSection['subtotal_nilai_batas_bawah'] : null;
            $paTotalPct = $paTable['totals']['nilai_batas_bawah'];
            $paTotalAntaraPct = $paTable['totals']['nilai_antara'];

            // Masukkan ke statistik dashboard per layanan (berbasis master CSO layanan)
            if (isset($serviceBuckets[$templateKey]) && stripos($userLayanan, 'NON CSO') === false) {
                $serviceBuckets[$templateKey]['total_naker']++;
                if ($hasNonLabulValue && $paTotalPct !== null) {
                    $serviceBuckets[$templateKey]['scored_naker']++;
                    $serviceBuckets[$templateKey]['sum_pa_batas'] += (float) $paTotalPct;
                    $serviceBuckets[$templateKey]['sum_pa_antara'] += (float) ($paTotalAntaraPct ?? $paTotalPct);
                }
            }

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $haystack = mb_strtolower(implode(' ', [
                    $user->name,
                    $user->email,
                    $user->finger_id ?? '',
                    $userTl,
                    $userLayanan,
                    $user->jabatan ?? '',
                ]));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }

            if ($teamLeader !== '' && strcasecmp($userTl, $teamLeader) !== 0) {
                continue;
            }

            if ($layanan !== '' && strcasecmp($userLayanan, $layanan) !== 0) {
                continue;
            }

            $resignedYear = $user->resigned_year ?: $kuota?->resigned_year;
            $resignedMonth = $user->resigned_month ?: $kuota?->resigned_month;
            $isResignedThisMonth = $resignedYear === $tahun && $resignedMonth === $bulan;

            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'jabatan' => $user->jabatan,
                'finger_id' => $user->finger_id ?: $kuota?->finger_id,
                'team_leader' => $userTl !== '' ? $userTl : null,
                'layanan' => $userLayanan !== '' ? $userLayanan : null,
                'site' => $userSite !== '' ? $userSite : null,
                'has_labul' => $labul !== null,
                'is_resigned' => false,
                'is_resigned_this_month' => $isResignedThisMonth,
                'is_deleted_user' => false,
                'resign_effective_label' => $isResignedThisMonth ? $user->resign_effective_label : null,
                'kedisiplinan' => $labul ? [
                    'kehadiran_pct' => (float) $labul->kehadiran_pct,
                    'kehadiran_dengan_cuti_pct' => (float) $labul->kehadiran_dengan_cuti_pct,
                    'ketepatan_hadir_pct' => (float) $labul->ketepatan_hadir_pct,
                    'jumlah_telat' => (int) $labul->jumlah_telat,
                    'total_late_minutes' => (int) $labul->total_late_minutes,
                    'sk_days' => (int) $labul->sk_days,
                    'iz_days' => (int) $labul->iz_days,
                    'ik_days' => (int) $labul->ik_days,
                    'al_days' => (int) $labul->al_days,
                    'cuti_days' => (int) $labul->cuti_days,
                    'ctsk_days' => (int) $labul->ctsk_days,
                    'ctd_days' => (int) $labul->ctd_days,
                ] : null,
                'template_key' => $templateKey,
                'pa_produktivitas_pct' => $paProdPct,
                'pa_kinerja_layanan_pct' => $paKinerjaPct,
                'pa_total_pct' => $paTotalPct,
                'pa_total_antara_pct' => $paTotalAntaraPct,
                'produktivitas_status' => $paProdPct !== null ? 'ready' : 'pending',
                'kinerja_layanan_status' => $paKinerjaPct !== null ? 'ready' : 'pending',
            ];
        }

        // Tetap tampilkan naker yang sudah dihapus dari tabel users namun masih memiliki data Labul pada bulan tersebut
        foreach ($labulEntries as $entry) {
            if (isset($matchedLabulIds[$entry->id])) {
                continue;
            }
            // Jika user masih ada tapi sudah difilter karena resign di bulan sebelumnya, jangan munculkan ulang
            if ($entry->user_id && $users->contains('id', $entry->user_id)) {
                continue;
            }

            $entryLayanan = trim((string) ($entry->layanan ?? ''));
            $entrySite = trim((string) ($entry->site ?? 'SMG'));
            if ($entryLayanan !== '') {
                $layananSet[$entryLayanan] = true;
            }

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $haystack = mb_strtolower(implode(' ', [
                    $entry->nama,
                    $entry->username_sip ?? '',
                    $entryLayanan,
                    $entry->level ?? '',
                ]));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }

            if ($teamLeader !== '') {
                continue;
            }

            if ($layanan !== '' && strcasecmp($entryLayanan, $layanan) !== 0) {
                continue;
            }

            $rows[] = [
                'id' => null,
                'labul_entry_id' => $entry->id,
                'name' => $entry->nama,
                'email' => $entry->username_sip ? "{$entry->username_sip}@ts.internal" : '-',
                'roles' => ['Arsip Labul'],
                'jabatan' => $entry->level,
                'finger_id' => null,
                'team_leader' => null,
                'layanan' => $entryLayanan !== '' ? $entryLayanan : null,
                'site' => $entrySite !== '' ? $entrySite : null,
                'has_labul' => true,
                'is_resigned' => false,
                'is_resigned_this_month' => false,
                'is_deleted_user' => true,
                'resign_effective_label' => null,
                'kedisiplinan' => [
                    'kehadiran_pct' => (float) $entry->kehadiran_pct,
                    'kehadiran_dengan_cuti_pct' => (float) $entry->kehadiran_dengan_cuti_pct,
                    'ketepatan_hadir_pct' => (float) $entry->ketepatan_hadir_pct,
                    'jumlah_telat' => (int) $entry->jumlah_telat,
                    'total_late_minutes' => (int) $entry->total_late_minutes,
                    'sk_days' => (int) $entry->sk_days,
                    'iz_days' => (int) $entry->iz_days,
                    'ik_days' => (int) $entry->ik_days,
                    'al_days' => (int) $entry->al_days,
                    'cuti_days' => (int) $entry->cuti_days,
                    'ctsk_days' => (int) $entry->ctsk_days,
                    'ctd_days' => (int) $entry->ctd_days,
                ],
                'produktivitas_status' => 'pending',
                'kinerja_layanan_status' => 'pending',
            ];
        }

        $withLabul = array_values(array_filter($rows, fn ($r) => $r['has_labul']));
        $avgKehadiran = count($withLabul) > 0
            ? round(array_sum(array_map(fn ($r) => $r['kedisiplinan']['kehadiran_pct'], $withLabul)) / count($withLabul), 2)
            : null;
        $avgKetepatan = count($withLabul) > 0
            ? round(array_sum(array_map(fn ($r) => $r['kedisiplinan']['ketepatan_hadir_pct'], $withLabul)) / count($withLabul), 2)
            : null;

        $teamLeaders = array_keys($teamLeaderSet);
        sort($teamLeaders, SORT_NATURAL | SORT_FLAG_CASE);

        $layanans = array_keys($layananSet);
        sort($layanans, SORT_NATURAL | SORT_FLAG_CASE);

        $serviceSummaries = [];
        foreach ($serviceBuckets as $b) {
            $serviceSummaries[] = [
                'key' => $b['key'],
                'label' => $b['label'],
                'total_naker' => $b['total_naker'],
                'scored_naker' => $b['scored_naker'],
                'avg_pa_pct' => $b['scored_naker'] > 0
                    ? round($b['sum_pa_batas'] / $b['scored_naker'], 2)
                    : null,
                'avg_pa_antara_pct' => $b['scored_naker'] > 0
                    ? round($b['sum_pa_antara'] / $b['scored_naker'], 2)
                    : null,
            ];
        }

        return response()->json([
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'available_periods' => $availablePeriods,
            'filters' => [
                'team_leaders' => $teamLeaders,
                'layanans' => $layanans,
            ],
            'summary' => [
                'total_naker' => count($rows),
                'with_labul' => count($withLabul),
                'avg_kehadiran_pct' => $avgKehadiran,
                'avg_ketepatan_hadir_pct' => $avgKetepatan,
                'service_summaries' => $serviceSummaries,
            ],
            'data' => $rows,
        ]);
    }

    private function resolvePeriod(Request $request): array
    {
        $availablePeriods = CutiLabulEntry::query()
            ->select('tahun', 'bulan')
            ->distinct()
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->get()
            ->map(fn ($row) => [
                'tahun' => (int) $row->tahun,
                'bulan' => (int) $row->bulan,
            ])
            ->values()
            ->all();

        $reqTahun = $request->query('tahun');
        $reqBulan = $request->query('bulan');

        if ($reqTahun && $reqBulan) {
            return [(int) $reqTahun, (int) $reqBulan, $availablePeriods];
        }

        // Default selalu bulan & tahun saat ini (bukan bulan Labul terakhir)
        return [(int) now()->year, (int) now()->month, $availablePeriods];
    }

    private function buildProfilePayload(User $user, int $tahun, int $bulan, array $availablePeriods): array
    {
        $user->loadMissing('roles');

        $kuota = CutiKuota::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->first();

        $normName = $this->normalizeName($user->name);
        $userMasterLayanan = trim((string) ($user->jabatan ?: ($kuota?->layanan ?? '')));
        $candidateLabuls = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where(function ($q) use ($user, $normName) {
                $q->where('user_id', $user->id);
                if ($normName !== '') {
                    $q->orWhere('norm_nama', $normName);
                }
            })
            ->get();
        $labul = $this->pickBestLabulEntry($candidateLabuls, $userMasterLayanan);

        $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
        $userLayanan = $this->resolveUserLayanan($user, $kuota, $labul);
        $userSite = trim((string) ($kuota?->site ?: ($labul?->site ?? 'SMG')));

        $kehadiranPct = $labul ? (float) $labul->kehadiran_pct : null;
        $ketepatanPct = $labul ? (float) $labul->ketepatan_hadir_pct : null;

        // Tentukan template PA strictly dari layanan master data naker terbaru
        $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);

        $valuesByCode = [];
        $sourcesByCode = [];

        if ($kehadiranPct !== null) {
            $valuesByCode['kehadiran'] = $kehadiranPct;
            $sourcesByCode['kehadiran'] = 'Labul';
        }
        if ($ketepatanPct !== null) {
            $valuesByCode['ketepatan_hadir'] = $ketepatanPct;
            $sourcesByCode['ketepatan_hadir'] = 'Labul';
        }

        // Default Interactive Briefing (IB) = 100% untuk semua layanan
        $valuesByCode['interactive_briefing'] = 100.0;
        $sourcesByCode['interactive_briefing'] = 'Default';

        // Timpa / isi indikator manual dari tabel report_pa_values
        // (kehadiran & ketepatan_hadir tetap terkunci dari Labul)
        $savedValues = ReportPaValue::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get();

        foreach ($savedValues as $sv) {
            $code = (string) $sv->indicator_code;
            if (in_array($code, ['kehadiran', 'ketepatan_hadir'], true)) {
                continue;
            }
            if ($sv->value_text !== null && $sv->value_text !== '') {
                $valuesByCode[$code] = $sv->value_text;
                $sourcesByCode[$code] = 'Manual';
            } elseif ($sv->value_numeric !== null) {
                $valuesByCode[$code] = (float) $sv->value_numeric;
                $sourcesByCode[$code] = 'Manual';
            }
        }

        // Prioritas target: 1) Override per akun naker -> 2) Setting per layanan -> 3) Default template
        $serviceTargetOverrides = ReportPaTarget::query()
            ->where('template_key', $templateKey)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->pluck('target_value', 'indicator_code')
            ->map(fn ($v) => (float) $v)
            ->all();

        $userTargetOverrides = ReportPaUserTarget::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->pluck('target_value', 'indicator_code')
            ->map(fn ($v) => (float) $v)
            ->all();

        $effectiveTargetOverrides = array_merge($serviceTargetOverrides, $userTargetOverrides);

        $paTable = $this->formulaService->buildPaTable($templateKey, $valuesByCode, $sourcesByCode, $effectiveTargetOverrides);

        $prodSection = collect($paTable['sections'])->firstWhere('key', 'produktivitas');
        $kinerjaSection = collect($paTable['sections'])->firstWhere('key', 'kinerja_layanan');

        $formatUnit = function (array $item): string {
            $unit = strtolower((string) ($item['satuan'] ?? ''));
            if (!empty($item['display_as_pct']) || $unit === 'persen') return '%';
            if ($unit === 'detik') return ' detik';
            return '';
        };

        $kedisiplinan = [
            'has_data' => $labul !== null,
            'source' => $labul ? 'Labul' : null,
            'kehadiran_pct' => $kehadiranPct,
            'kehadiran_dengan_cuti_pct' => $labul ? (float) $labul->kehadiran_dengan_cuti_pct : null,
            'ketepatan_hadir_pct' => $ketepatanPct,
            'total_hari_kerja' => $labul ? (int) $labul->total_hari_kerja : 0,
            'total_masuk_tanpa_cuti' => $labul ? (int) $labul->total_masuk_tanpa_cuti : 0,
            'total_tidak_masuk_tanpa_cuti' => $labul ? (int) $labul->total_tidak_masuk_tanpa_cuti : 0,
            'total_masuk_dengan_cuti' => $labul ? (int) $labul->total_masuk_dengan_cuti : 0,
            'total_tidak_masuk_dengan_cuti' => $labul ? (int) $labul->total_tidak_masuk_dengan_cuti : 0,
            'jumlah_telat' => $labul ? (int) $labul->jumlah_telat : 0,
            'total_late_minutes' => $labul ? (int) $labul->total_late_minutes : 0,
            'sk_days' => $labul ? (int) $labul->sk_days : 0,
            'iz_days' => $labul ? (int) $labul->iz_days : 0,
            'ik_days' => $labul ? (int) $labul->ik_days : 0,
            'al_days' => $labul ? (int) $labul->al_days : 0,
            'cuti_days' => $labul ? (int) $labul->cuti_days : 0,
            'ctsk_days' => $labul ? (int) $labul->ctsk_days : 0,
            'ctd_days' => $labul ? (int) $labul->ctd_days : 0,
            'tr_days' => $labul ? (int) $labul->tr_days : 0,
            'catatan' => $labul?->catatan,
            'ket_telat' => $labul?->ket_telat,
            'ket_sakit_ctd' => $labul?->ket_sakit_ctd,
            'cuti_tahunan' => $kuota ? [
                'hak_cuti' => (int) $kuota->hak_cuti,
                'cuti_diambil' => (int) $kuota->cuti_diambil,
                'sisa_cuti' => (int) $kuota->sisa_cuti,
                'total_ctd' => (int) $kuota->total_ctd,
                'status_cuti' => $kuota->status_cuti,
            ] : null,
        ];

        $produktivitas = [
            'has_data' => ($prodSection['filled_count'] ?? 0) > 0,
            'source' => null,
            'bobot' => $prodSection['subtotal_bobot'] ?? 35.00,
            'metrics' => collect($prodSection['items'] ?? [])->map(fn ($it) => [
                'label' => $it['indikator'],
                'value' => $it['realisasi'],
                'unit' => $formatUnit($it),
            ])->values()->all(),
            'note' => 'Data belum tersedia di database. Akan terisi setelah Upload Data Tarikan dihubungkan.',
        ];

        $kinerjaLayanan = [
            'has_data' => ($kinerjaSection['filled_count'] ?? 0) > 0,
            'source' => null,
            'bobot' => $kinerjaSection['subtotal_bobot'] ?? 30.00,
            'metrics' => collect($kinerjaSection['items'] ?? [])->map(fn ($it) => [
                'label' => $it['indikator'],
                'value' => $it['realisasi'],
                'unit' => $formatUnit($it),
            ])->values()->all(),
            'note' => 'Data belum tersedia di database. Akan terisi setelah Upload Data Tarikan dihubungkan.',
        ];

        $docMonth = str_pad((string) $bulan, 2, '0', STR_PAD_LEFT);
        $docYear = substr((string) $tahun, -2);
        $docNumber = "ICONNET/F.PA/{$docMonth}-{$docYear}/00";

        return [
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'doc_number' => $docNumber,
            'template_key' => $paTable['template_key'],
            'template_label' => $paTable['template_label'],
            'available_periods' => $availablePeriods,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'jabatan' => $user->jabatan,
                'nik' => $user->finger_id ?: $kuota?->finger_id,
                'finger_id' => $user->finger_id ?: $kuota?->finger_id,
                'team_leader' => $userTl !== '' ? $userTl : null,
                'layanan' => $userLayanan !== '' ? $userLayanan : null,
                'site' => $userSite !== '' ? $userSite : null,
                'join_date' => $user->join_date?->format('Y-m-d') ?: $kuota?->join_date?->format('Y-m-d'),
                'is_resigned' => $user->isResignedForPeriod($tahun, $bulan),
            ],
            'categories' => [
                'kedisiplinan' => $kedisiplinan,
                'produktivitas' => $produktivitas,
                'kinerja_layanan' => $kinerjaLayanan,
            ],
            'pa_table' => $paTable,
        ];
    }

    /**
     * Sinkronkan layanan PA selalu mengikuti master data naker terbaru:
     * users.jabatan -> cuti_kuotas.layanan -> cuti_labul_entries.layanan
     */
    private function resolveUserLayanan(User $user, ?CutiKuota $kuota, ?CutiLabulEntry $labul): string
    {
        $jabatan = trim((string) ($user->jabatan ?? ''));
        if ($jabatan !== '') {
            return $jabatan;
        }
        $kuotaLayanan = trim((string) ($kuota?->layanan ?? ''));
        if ($kuotaLayanan !== '') {
            return $kuotaLayanan;
        }
        return trim((string) ($labul?->layanan ?? ''));
    }

    /**
     * Jika 1 user punya lebih dari 1 baris Labul di periode yang sama,
     * prioritaskan baris yang template layanannya cocok dengan layanan aktif naker.
     */
    private function pickBestLabulEntry($entries, string $masterLayanan): ?CutiLabulEntry
    {
        if (!$entries || $entries->isEmpty()) {
            return null;
        }
        if ($entries->count() === 1) {
            return $entries->first();
        }
        if ($masterLayanan !== '') {
            $targetKey = $this->formulaService->resolveTemplateKey($masterLayanan);
            $matched = $entries->first(function (CutiLabulEntry $entry) use ($targetKey) {
                return $this->formulaService->resolveTemplateKey($entry->layanan) === $targetKey;
            });
            if ($matched) {
                return $matched;
            }
        }
        return $entries->sortByDesc('id')->first();
    }

    private function normalizeName(?string $value): string
    {
        $clean = strtolower(trim((string) $value));
        $clean = preg_replace('/\s+/', ' ', $clean);
        return (string) $clean;
    }
}
