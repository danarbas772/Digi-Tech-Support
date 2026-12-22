<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiKuota;
use App\Models\CutiLabul;
use App\Models\CutiLabulEntry;
use App\Services\CutiRuleService;
use App\Services\LabulImportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CutiLabulController extends Controller
{
    public function __construct(
        private LabulImportService $labulService,
        private CutiRuleService $ruleService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $nowWib = Carbon::now('Asia/Jakarta');
        $targetYear = (int)$request->input('tahun', $nowWib->year);
        if ($targetYear < 2020 || $targetYear > 2050) {
            $targetYear = (int)$nowWib->year;
        }

        $this->ruleService->syncAllKuotas($targetYear);

        $labuls = CutiLabul::with('uploader:id,name')
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->get()
            ->map(function (CutiLabul $labul) {
                $monthLabel = LabulImportService::MONTH_NAMES_ID[$labul->bulan] ?? (string)$labul->bulan;
                return [
                    'id'                    => $labul->id,
                    'title'                 => $labul->title,
                    'tahun'                 => (int)$labul->tahun,
                    'bulan'                 => (int)$labul->bulan,
                    'month_name'            => "{$monthLabel} {$labul->tahun}",
                    'layanan'               => $labul->layanan,
                    'site'                  => $labul->site,
                    'source_type'           => $labul->source_type,
                    'original_filename'     => $labul->original_filename,
                    'mime_type'             => $labul->mime_type,
                    'file_size'             => (int)($labul->file_size ?? 0),
                    'source_sheet'          => $labul->source_sheet,
                    'has_sheets_preview'    => !empty($labul->sheets_data) || ($labul->file_path && Storage::disk('local')->exists($labul->file_path)),
                    'has_file'              => (bool)($labul->file_path && Storage::disk('local')->exists($labul->file_path)),
                    'sheets_count'          => is_array($labul->sheets_data) ? count($labul->sheets_data) : ($labul->source_type === 'MANUAL' ? 1 : 0),
                    'notes'                 => $labul->notes,
                    'imported_nakers_count' => (int)$labul->imported_nakers_count,
                    'below_hundred_count'   => (int)$labul->below_hundred_count,
                    'uploader_name'         => $labul->uploader?->name ?? 'Desk Control',
                    'created_at'            => $labul->created_at?->toIso8601String(),
                    'updated_at'            => $labul->updated_at?->toIso8601String(),
                ];
            })
            ->values();

        $kuotaQuery = CutiKuota::where('tahun', $targetYear)->orderBy('nama');
        if ($request->filled('layanan')) {
            $kuotaQuery->where('layanan', trim((string)$request->input('layanan')));
        }
        if ($request->filled('search')) {
            $s = trim((string)$request->input('search'));
            $kuotaQuery->where(function ($q) use ($s) {
                $q->where('nama', 'LIKE', "%{$s}%")
                  ->orWhere('layanan', 'LIKE', "%{$s}%");
            });
        }

        $nakers = $kuotaQuery->get()->map(function (CutiKuota $k) {
            $khd = round((float)($k->kehadiran_pct ?? 100.0), 2);
            $ktp = round((float)($k->ketepatan_hadir_pct ?? 100.0), 2);
            $eligibleAttendance = ($khd >= 100.0 && $ktp >= 100.0);
            return [
                'kuota_id'                 => $k->id,
                'user_id'                  => $k->user_id,
                'nama'                     => $k->nama,
                'layanan'                  => $k->layanan,
                'kehadiran_pct'            => $khd,
                'ketepatan_hadir_pct'      => $ktp,
                'total_late_minutes'       => (int)($k->total_late_minutes ?? 0),
                'eligible_cuti_attendance' => $eligibleAttendance,
                'eligible_req_off'         => $eligibleAttendance,
            ];
        })->values();

        return response()->json([
            'latest_labul' => $this->labulService->getLatestLabulSummary(),
            'labuls'       => $labuls,
            'tahun'        => $targetYear,
            'nakers'       => $nakers,
        ]);
    }

    public function show(CutiLabul $labul): JsonResponse
    {
        $labul->load('uploader:id,name');
        $monthLabel = LabulImportService::MONTH_NAMES_ID[$labul->bulan] ?? (string)$labul->bulan;
        $rawEntries = $labul->entries()->orderBy('nama')->get();

        // Lazy backfill / self-healing jika arsip lama atau tersimpan dari pembaca tanpa metadata format (%) & merge
        $sheets = $labul->sheets_data;
        $researchSummary = $labul->research_summary;
        $needsSheetUpgrade = empty($sheets);
        if (!$needsSheetUpgrade && is_array($sheets) && $labul->source_type === 'FILE') {
            foreach ($sheets as $sh) {
                $rowCnt = (int)($sh['row_count'] ?? count($sh['rows'] ?? []));
                $colCnt = (int)($sh['col_count'] ?? count($sh['rows'][0] ?? []));
                if ($rowCnt >= 3 && $colCnt >= 5 && empty($sh['percent_cols']) && empty($sh['merges']) && (int)($sh['formula_count'] ?? 0) === 0) {
                    $needsSheetUpgrade = true;
                    break;
                }
            }
        }

        if ($needsSheetUpgrade && $labul->file_path && Storage::disk('local')->exists($labul->file_path)) {
            try {
                $fullPath = Storage::disk('local')->path($labul->file_path);
                $ext = strtolower(pathinfo((string)($labul->original_filename ?: $labul->file_path), PATHINFO_EXTENSION) ?: 'xlsx');
                $parsed = $this->labulService->parseSpreadsheet($fullPath, $ext, null, $labul->original_filename);
                $sheets = $parsed['sheets'] ?? null;
                $researchSummary = $parsed['research_summary'] ?? $researchSummary;
                if (!empty($sheets)) {
                    $labul->sheets_data = $sheets;
                    if (!empty($researchSummary)) {
                        $labul->research_summary = $researchSummary;
                    }
                    $labul->save();
                }
            } catch (\Throwable) {
                // Pertahankan sheets sebelumnya jika file di disk gagal dibaca ulang
            }
        }
        if (empty($sheets)) {
            $sheets = $this->labulService->buildSyntheticSheetsFromEntries($labul, $rawEntries);
        }

        $entries = $rawEntries->map(function (CutiLabulEntry $e) {
            $khd = round((float)$e->kehadiran_pct, 2);
            $khdIncl = round((float)($e->kehadiran_dengan_cuti_pct ?? $khd), 2);
            $ktp = round((float)$e->ketepatan_hadir_pct, 2);
            $eligibleAttendance = ($khd >= 100.0 && $ktp >= 100.0);
            return [
                'id'                            => $e->id,
                'nama'                          => $e->nama,
                'username_sip'                  => $e->username_sip,
                'layanan'                       => $e->layanan,
                'site'                          => $e->site,
                'gender'                        => $e->gender,
                'level'                         => $e->level,
                'total_hari_kerja'              => (int)$e->total_hari_kerja,
                'sk_days'                       => (int)$e->sk_days,
                'iz_days'                       => (int)$e->iz_days,
                'ik_days'                       => (int)$e->ik_days,
                'al_days'                       => (int)$e->al_days,
                'cuti_days'                     => (int)$e->cuti_days,
                'ctsk_days'                     => (int)$e->ctsk_days,
                'ctd_days'                      => (int)$e->ctd_days,
                'rsgn_days'                     => (int)$e->rsgn_days,
                'tr_days'                       => (int)$e->tr_days,
                'total_tidak_masuk_tanpa_cuti'  => (int)$e->total_tidak_masuk_tanpa_cuti,
                'total_masuk_tanpa_cuti'        => (int)$e->total_masuk_tanpa_cuti,
                'total_tidak_masuk_dengan_cuti' => (int)$e->total_tidak_masuk_dengan_cuti,
                'total_masuk_dengan_cuti'       => (int)$e->total_masuk_dengan_cuti,
                'jumlah_telat'                  => (int)$e->jumlah_telat,
                'total_ketepatan_hadir'         => (int)$e->total_ketepatan_hadir,
                'kehadiran_pct'                 => $khd,
                'kehadiran_dengan_cuti_pct'     => $khdIncl,
                'ketepatan_hadir_pct'           => $ktp,
                'total_late_minutes'            => (int)$e->total_late_minutes,
                'catatan'                       => $e->catatan,
                'ket_telat'                     => $e->ket_telat,
                'ket_sakit_ctd'                 => $e->ket_sakit_ctd,
                'daily_shifts'                  => $e->daily_shifts ?? [],
                'eligible_cuti_attendance'      => $eligibleAttendance,
                'eligible_req_off'              => $eligibleAttendance,
            ];
        })->values();

        return response()->json([
            'labul' => [
                'id'                    => $labul->id,
                'title'                 => $labul->title,
                'tahun'                 => (int)$labul->tahun,
                'bulan'                 => (int)$labul->bulan,
                'month_name'            => "{$monthLabel} {$labul->tahun}",
                'layanan'               => $labul->layanan,
                'site'                  => $labul->site,
                'source_type'           => $labul->source_type,
                'source_sheet'          => $labul->source_sheet,
                'original_filename'     => $labul->original_filename,
                'mime_type'             => $labul->mime_type,
                'file_size'             => (int)($labul->file_size ?? 0),
                'has_file'              => (bool)($labul->file_path && Storage::disk('local')->exists($labul->file_path)),
                'notes'                 => $labul->notes,
                'imported_nakers_count' => (int)$labul->imported_nakers_count,
                'below_hundred_count'   => (int)$labul->below_hundred_count,
                'uploader_name'         => $labul->uploader?->name ?? 'Desk Control',
                'created_at'            => $labul->created_at?->toIso8601String(),
            ],
            'research_summary' => $researchSummary,
            'sheets'           => $sheets,
            'entries'          => $entries,
        ]);
    }

    public function downloadFile(CutiLabul $labul): BinaryFileResponse|JsonResponse
    {
        if (!$labul->file_path || !Storage::disk('local')->exists($labul->file_path)) {
            return response()->json(['message' => 'File asli Labul tidak ditemukan di penyimpanan server.'], 404);
        }

        $fullPath = Storage::disk('local')->path($labul->file_path);
        $filename = str_replace('"', '', $labul->original_filename ?: "labul-{$labul->tahun}-{$labul->bulan}.xlsx");
        $mimeType = $labul->mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');

        return response()->file($fullPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function downloadTemplate(Request $request): Response
    {
        $year = (int)$request->input('tahun', Carbon::now('Asia/Jakarta')->year);
        $this->ruleService->syncAllKuotas($year);
        $rows = CutiKuota::where('tahun', $year)->orderBy('nama')->get();

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['NO', 'NAMA', 'LAYANAN', 'KEHADIRAN (%)', 'KETEPATAN HADIR (%)', 'KETERLAMBATAN (MENIT)', 'CATATAN']);
        foreach ($rows as $idx => $r) {
            fputcsv($fh, [
                $idx + 1,
                $r->nama,
                $r->layanan,
                number_format((float)($r->kehadiran_pct ?? 100), 2, '.', ''),
                number_format((float)($r->ketepatan_hadir_pct ?? 100), 2, '.', ''),
                (int)($r->total_late_minutes ?? 0),
                '',
            ]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="TEMPLATE_LABUL_KEHADIRAN.csv"',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $request->validate([
            'file'    => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'layanan' => ['nullable', 'string', 'max:255'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        if ($ext === 'txt') $ext = 'csv';

        try {
            $parsed = $this->labulService->parseSpreadsheet(
                $file->getRealPath(),
                $ext,
                $request->filled('layanan') ? trim((string)$request->input('layanan')) : null,
                $file->getClientOriginalName()
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'detected' => true,
            'preview'  => $parsed,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file'               => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'tahun'              => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'              => ['required', 'integer', 'min:1', 'max:12'],
            'layanan'            => ['nullable', 'string', 'max:255'],
            'title'              => ['nullable', 'string', 'max:255'],
            'notes'              => ['nullable', 'string', 'max:1000'],
            'auto_detect_period' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        if ($ext === 'txt') $ext = 'csv';

        $layananFilter = !empty($validated['layanan']) ? trim((string)$validated['layanan']) : null;

        try {
            $parsed = $this->labulService->parseSpreadsheet(
                $file->getRealPath(),
                $ext,
                $layananFilter,
                $file->getClientOriginalName()
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $autoDetect = filter_var($request->input('auto_detect_period', false), FILTER_VALIDATE_BOOLEAN);
        $tahun = ($autoDetect && !empty($parsed['detected_tahun'])) ? (int)$parsed['detected_tahun'] : (int)$validated['tahun'];
        $bulan = ($autoDetect && !empty($parsed['detected_bulan'])) ? (int)$parsed['detected_bulan'] : (int)$validated['bulan'];
        $monthLabel = LabulImportService::MONTH_NAMES_ID[$bulan] ?? (string)$bulan;
        $title = trim((string)($validated['title'] ?? '')) ?: "Labul Kehadiran {$monthLabel} {$tahun}";

        $storeExt = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $storedFilename = sprintf('%04d_%02d_%s.%s', $tahun, $bulan, Str::uuid()->toString(), $storeExt);
        $storedPath = Storage::disk('local')->putFileAs("cuti-labuls/{$tahun}", $file, $storedFilename);

        $labul = CutiLabul::create([
            'title'             => $title,
            'tahun'             => $tahun,
            'bulan'             => $bulan,
            'layanan'           => $layananFilter ?: 'ALL LAYANAN',
            'site'              => $parsed['detected_site'] ?? null,
            'source_type'       => 'FILE',
            'original_filename' => $file->getClientOriginalName(),
            'file_path'         => $storedPath,
            'mime_type'         => $file->getClientMimeType() ?: $file->getMimeType(),
            'file_size'         => $file->getSize(),
            'notes'             => $validated['notes'] ?? null,
            'source_sheet'      => $parsed['source_sheet'] ?? null,
            'sheets_data'       => $parsed['sheets'] ?? null,
            'research_summary'  => $parsed['research_summary'] ?? null,
            'uploaded_by'       => $request->user()?->id,
        ]);

        $this->labulService->persistLabulEntries($labul, $parsed['entries']);

        return response()->json([
            'message' => "Labul '{$labul->title}' berhasil diunggah ({$labul->imported_nakers_count} naker, {$labul->below_hundred_count} naker < 100%). Parameter kelayakan Cuti Tahunan (wajib 100%) telah diperbarui.",
            'data'    => $labul->fresh(),
        ], 201);
    }

    public function storeManual(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun'                        => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'                        => ['required', 'integer', 'min:1', 'max:12'],
            'title'                        => ['nullable', 'string', 'max:255'],
            'notes'                        => ['nullable', 'string', 'max:1000'],
            'entries'                      => ['required', 'array', 'min:1'],
            'entries.*.nama'               => ['required', 'string', 'max:255'],
            'entries.*.user_id'            => ['nullable', 'integer'],
            'entries.*.layanan'            => ['nullable', 'string', 'max:255'],
            'entries.*.kehadiran_pct'      => ['required', 'numeric', 'min:0', 'max:100'],
            'entries.*.ketepatan_hadir_pct'=> ['required', 'numeric', 'min:0', 'max:100'],
            'entries.*.total_late_minutes' => ['nullable', 'integer', 'min:0'],
            'entries.*.catatan'            => ['nullable', 'string', 'max:255'],
        ]);

        $tahun = (int)$validated['tahun'];
        $bulan = (int)$validated['bulan'];
        $monthLabel = LabulImportService::MONTH_NAMES_ID[$bulan] ?? (string)$bulan;
        $title = trim((string)($validated['title'] ?? '')) ?: "Input Manual Labul {$monthLabel} {$tahun}";

        $labul = CutiLabul::where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where('source_type', 'MANUAL')
            ->first();

        $mergedEntries = [];
        if ($labul) {
            foreach ($labul->entries()->get() as $existing) {
                $mergedEntries[$existing->norm_nama] = [
                    'nama'                => $existing->nama,
                    'user_id'             => $existing->user_id,
                    'layanan'             => $existing->layanan,
                    'kehadiran_pct'       => (float)$existing->kehadiran_pct,
                    'ketepatan_hadir_pct' => (float)$existing->ketepatan_hadir_pct,
                    'total_late_minutes'  => (int)$existing->total_late_minutes,
                    'catatan'             => $existing->catatan,
                ];
            }
            $labul->update([
                'title'       => $title,
                'notes'       => $validated['notes'] ?? $labul->notes,
                'uploaded_by' => $request->user()?->id,
            ]);
        } else {
            $labul = CutiLabul::create([
                'title'       => $title,
                'tahun'       => $tahun,
                'bulan'       => $bulan,
                'layanan'     => 'ALL LAYANAN',
                'source_type' => 'MANUAL',
                'notes'       => $validated['notes'] ?? null,
                'uploaded_by' => $request->user()?->id,
            ]);
        }

        foreach ($validated['entries'] as $row) {
            $norm = $this->ruleService->normalizeName((string)$row['nama']);
            if ($norm === '') continue;
            $mergedEntries[$norm] = [
                'nama'                => trim((string)$row['nama']),
                'user_id'             => $row['user_id'] ?? null,
                'layanan'             => $row['layanan'] ?? null,
                'kehadiran_pct'       => round((float)$row['kehadiran_pct'], 2),
                'ketepatan_hadir_pct' => round((float)$row['ketepatan_hadir_pct'], 2),
                'total_late_minutes'  => (int)($row['total_late_minutes'] ?? 0),
                'catatan'             => $row['catatan'] ?? null,
            ];
        }

        $this->labulService->persistLabulEntries($labul, array_values($mergedEntries));

        return response()->json([
            'message' => "Data kehadiran & ketepatan hadir {$monthLabel} {$tahun} berhasil disimpan ({$labul->imported_nakers_count} naker, {$labul->below_hundred_count} naker < 100%).",
            'data'    => $labul->fresh(),
        ]);
    }

    public function destroy(CutiLabul $labul): JsonResponse
    {
        $affected = $labul->entries()->get(['norm_nama', 'user_id'])->unique('norm_nama')->values();

        if ($labul->file_path && Storage::disk('local')->exists($labul->file_path)) {
            Storage::disk('local')->delete($labul->file_path);
        }

        $title = $labul->title;
        $labul->delete();

        foreach ($affected as $meta) {
            $this->labulService->recalculateNakerKuotaFromLatestLabul($meta->norm_nama, $meta->user_id);
        }

        return response()->json([
            'message' => "Arsip Labul '{$title}' berhasil dihapus dan data kehadiran naker disinkronkan ulang.",
        ]);
    }
}
