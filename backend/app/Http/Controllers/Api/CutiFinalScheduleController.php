<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiFinalSchedule;
use App\Models\CutiRequest;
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
    private const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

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
            ->get()
            ->map(function (CutiFinalSchedule $item) {
                $item->periode_label = (self::MONTH_NAMES_ID[$item->bulan] ?? $item->bulan) . ' ' . $item->tahun;
                return $item;
            });

        return response()->json([
            'success' => true,
            'data'    => $items,
        ]);
    }

    /**
     * Upload file Jadwal Final (.xlsx/.xls/.csv/.pdf/.jpg/.png) dan opsional mengesahkan jadwal ACC bulan terkait.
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
            'file'                  => ['required', 'file', 'mimes:xlsx,xls,csv,pdf,jpg,jpeg,png', 'max:20480'],
            'tahun'                 => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'                 => ['required', 'integer', 'min:1', 'max:12'],
            'layanan'               => ['nullable', 'string', 'max:255'],
            'title'                 => ['nullable', 'string', 'max:255'],
            'notes'                 => ['nullable', 'string', 'max:1000'],
            'mark_company_approved' => ['nullable', 'boolean'],
        ]);

        $uploadedFile = $request->file('file');
        $originalFilename = $uploadedFile->getClientOriginalName();
        $ext = strtolower($uploadedFile->getClientOriginalExtension() ?: 'bin');
        $mimeType = $uploadedFile->getClientMimeType() ?: $uploadedFile->getMimeType();
        $fileSize = (int)$uploadedFile->getSize();

        $tahun = (int)$validated['tahun'];
        $bulan = (int)$validated['bulan'];
        $layanan = trim((string)($validated['layanan'] ?? '')) ?: 'ALL LAYANAN';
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
                'approved_requests_count' => $approvedCount,
                'uploaded_by'             => $user->id,
            ]);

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

        $extraMsg = $markCompanyApproved ? " ({$approvedCount} pengajuan ACC DC ikut disahkan ke Jadwal Final)." : '.';

        return response()->json([
            'success' => true,
            'message' => "Jadwal Final \"{$record->title}\" berhasil diunggah{$extraMsg}",
            'data'    => $record,
        ], 201);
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

        if (!$user->hasAnyRole(['Agent', 'TS', 'DC', 'SPV', 'Admin'])) {
            return response()->json(['message' => 'Anda tidak memiliki izin mengakses file Jadwal Final.'], 403);
        }

        if (!$finalSchedule->file_path || !Storage::disk('public')->exists($finalSchedule->file_path)) {
            return response()->json(['message' => 'File Jadwal Final tidak ditemukan di server.'], 404);
        }

        $fullPath = Storage::disk('public')->path($finalSchedule->file_path);
        $filename = str_replace('"', '', $finalSchedule->original_filename ?: 'jadwal-final.xlsx');
        $mimeType = $finalSchedule->mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');
        $isInline = str_ends_with(strtolower($filename), '.pdf')
            || str_starts_with(strtolower($mimeType), 'image/');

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
