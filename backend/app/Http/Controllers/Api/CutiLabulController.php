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
                    'source_type'           => $labul->source_type,
                    'original_filename'     => $labul->original_filename,
                    'source_sheet'          => $labul->source_sheet,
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
            return [
                'kuota_id'            => $k->id,
                'user_id'             => $k->user_id,
                'nama'                => $k->nama,
                'layanan'             => $k->layanan,
                'kehadiran_pct'       => $khd,
                'ketepatan_hadir_pct' => $ktp,
                'total_late_minutes'  => (int)($k->total_late_minutes ?? 0),
                'eligible_req_off'    => ($khd >= 100.0 && $ktp >= 100.0),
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
        $entries = $labul->entries()->orderBy('nama')->get()->map(function (CutiLabulEntry $e) {
            $khd = round((float)$e->kehadiran_pct, 2);
            $ktp = round((float)$e->ketepatan_hadir_pct, 2);
            return [
                'id'                  => $e->id,
                'nama'                => $e->nama,
                'username_sip'        => $e->username_sip,
                'layanan'             => $e->layanan,
                'kehadiran_pct'       => $khd,
                'ketepatan_hadir_pct' => $ktp,
                'total_late_minutes'  => (int)$e->total_late_minutes,
                'catatan'             => $e->catatan,
                'eligible_req_off'    => ($khd >= 100.0 && $ktp >= 100.0),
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
                'source_type'           => $labul->source_type,
                'original_filename'     => $labul->original_filename,
                'notes'                 => $labul->notes,
                'imported_nakers_count' => (int)$labul->imported_nakers_count,
                'below_hundred_count'   => (int)$labul->below_hundred_count,
                'uploader_name'         => $labul->uploader?->name ?? 'Desk Control',
            ],
            'entries' => $entries,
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
                $request->filled('layanan') ? trim((string)$request->input('layanan')) : null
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
            'file'    => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'tahun'   => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'   => ['required', 'integer', 'min:1', 'max:12'],
            'layanan' => ['nullable', 'string', 'max:255'],
            'title'   => ['nullable', 'string', 'max:255'],
            'notes'   => ['nullable', 'string', 'max:1000'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        if ($ext === 'txt') $ext = 'csv';

        $layananFilter = !empty($validated['layanan']) ? trim((string)$validated['layanan']) : null;

        try {
            $parsed = $this->labulService->parseSpreadsheet($file->getRealPath(), $ext, $layananFilter);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $tahun = (int)$validated['tahun'];
        $bulan = (int)$validated['bulan'];
        $monthLabel = LabulImportService::MONTH_NAMES_ID[$bulan] ?? (string)$bulan;
        $title = trim((string)($validated['title'] ?? '')) ?: "Labul Kehadiran {$monthLabel} {$tahun}";

        $storedPath = $file->store("cuti-labuls/{$tahun}", 'local');

        $labul = CutiLabul::create([
            'title'             => $title,
            'tahun'             => $tahun,
            'bulan'             => $bulan,
            'layanan'           => $layananFilter ?: 'ALL LAYANAN',
            'source_type'       => 'FILE',
            'original_filename' => $file->getClientOriginalName(),
            'file_path'         => $storedPath,
            'mime_type'         => $file->getClientMimeType(),
            'file_size'         => $file->getSize(),
            'notes'             => $validated['notes'] ?? null,
            'source_sheet'      => $parsed['source_sheet'] ?? null,
            'uploaded_by'       => $request->user()?->id,
        ]);

        $this->labulService->persistLabulEntries($labul, $parsed['entries']);

        return response()->json([
            'message' => "Labul '{$labul->title}' berhasil diunggah ({$labul->imported_nakers_count} naker, {$labul->below_hundred_count} naker < 100%). Parameter REQ OFF telah diperbarui.",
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
