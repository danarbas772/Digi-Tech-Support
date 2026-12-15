<?php

namespace App\Services;

use App\Models\CutiKuota;
use App\Models\CutiLabul;
use App\Models\CutiLabulEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LabulImportService
{
    public const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public function __construct(
        private CutiRuleService $ruleService,
        private FinalScheduleImportService $finalScheduleImportService,
    ) {}

    /**
     * Parse file Labul (.xlsx/.xls/.csv) menjadi daftar baris Kehadiran & Ketepatan Hadir naker.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheet(
        string $filePath,
        string $ext = 'xlsx',
        ?string $layananFilter = null
    ): array {
        $sheets = $this->finalScheduleImportService->readRawSheets($filePath, $ext);
        if (empty($sheets)) {
            throw new \InvalidArgumentException('Tidak ada sheet atau baris data yang terbaca dari file Labul.');
        }

        $parsedMap = [];
        $matchedSheet = '';
        $detectedCols = [];

        $users = User::all();
        $userByNorm = [];
        foreach ($users as $u) {
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $userByNorm[$norm] = $u;
            }
        }

        $targetNormLayanan = $layananFilter
            ? $this->finalScheduleImportService->normalizeLayananKey($layananFilter)
            : '';

        foreach ($sheets as $sheet) {
            $rows = $sheet['rows'] ?? [];
            if (count($rows) < 2) {
                continue;
            }

            $headerInfo = $this->detectLabulHeader($rows);
            if ($headerInfo === null) {
                continue;
            }

            if ($matchedSheet === '') {
                $matchedSheet = $sheet['name'] ?? 'Sheet1';
                $detectedCols = $headerInfo['labels'];
            }

            $colNama = $headerInfo['col_nama'];
            $colLay = $headerInfo['col_layanan'];
            $colKhd = $headerInfo['col_kehadiran'];
            $colKtp = $headerInfo['col_ketepatan'];
            $colLate = $headerInfo['col_late'];
            $colNote = $headerInfo['col_catatan'];

            $rowCount = count($rows);
            for ($r = $headerInfo['header_row'] + 1; $r < $rowCount; $r++) {
                $row = $rows[$r] ?? [];
                $rawNama = trim((string)($row[$colNama] ?? ''));
                if ($rawNama === '' || strlen($rawNama) < 2) {
                    continue;
                }
                $upperNama = strtoupper($rawNama);
                if (in_array($upperNama, ['NAMA', 'NAMA NAKER', 'NAMA AGENT', 'TOTAL', 'RATA-RATA', 'AVERAGE'], true)) {
                    continue;
                }

                $normNama = $this->ruleService->normalizeName($rawNama);
                if ($normNama === '') {
                    continue;
                }

                $matchedUser = $userByNorm[$normNama] ?? $this->ruleService->resolveMatchedUser($rawNama);
                $rawLayanan = $colLay !== null ? trim((string)($row[$colLay] ?? '')) : '';
                $resolvedLayanan = $this->ruleService->resolveUserLayanan($matchedUser, $rawLayanan ?: null);

                if ($targetNormLayanan !== '') {
                    $rowLayKey = $this->finalScheduleImportService->normalizeLayananKey($resolvedLayanan);
                    if ($rowLayKey !== $targetNormLayanan) {
                        continue;
                    }
                }

                $khd = $colKhd !== null
                    ? $this->parsePercentageValue($row[$colKhd] ?? null, 100.0)
                    : 100.0;
                $ktp = $colKtp !== null
                    ? $this->parsePercentageValue($row[$colKtp] ?? null, 100.0)
                    : $khd;
                $late = $colLate !== null
                    ? max(0, (int)round((float)str_replace(',', '.', preg_replace('/[^0-9.,-]/', '', (string)($row[$colLate] ?? '0')))))
                    : 0;
                $catatan = $colNote !== null ? trim((string)($row[$colNote] ?? '')) : null;

                $parsedMap[$normNama] = [
                    'nama'                => $matchedUser?->name ?: $rawNama,
                    'norm_nama'           => $normNama,
                    'user_id'             => $matchedUser?->id,
                    'matched_user'        => $matchedUser !== null,
                    'username_sip'        => $this->ruleService->resolveUsernameSip($matchedUser, $rawNama),
                    'layanan'             => $resolvedLayanan,
                    'kehadiran_pct'       => $khd,
                    'ketepatan_hadir_pct' => $ktp,
                    'total_late_minutes'  => $late,
                    'catatan'             => $catatan ?: null,
                    'eligible_req_off'    => ($khd >= 100.0 && $ktp >= 100.0),
                ];
            }
        }

        if (empty($parsedMap)) {
            throw new \InvalidArgumentException(
                'Format kolom Labul tidak dikenali atau belum ada data naker. Pastikan file memiliki kolom "Nama" dan "Kehadiran" / "Ketepatan Hadir".'
            );
        }

        $entries = array_values($parsedMap);
        usort($entries, fn($a, $b) => strcmp($a['nama'], $b['nama']));

        $belowHundred = count(array_filter($entries, fn($e) => !$e['eligible_req_off']));
        $layanans = collect($entries)->pluck('layanan')->filter()->unique()->sort()->values()->all();

        return [
            'source_sheet'     => $matchedSheet,
            'detected_columns' => $detectedCols,
            'nakers_count'     => count($entries),
            'below_hundred'    => $belowHundred,
            'full_hundred'     => count($entries) - $belowHundred,
            'layanans'         => $layanans,
            'entries'          => $entries,
        ];
    }

    /**
     * Simpan baris Labul (dari file maupun input manual DC) dan sinkronkan ke CutiKuota aktif.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public function persistLabulEntries(CutiLabul $labul, array $entries): void
    {
        $tahun = (int)$labul->tahun;
        $bulan = (int)$labul->bulan;
        $belowHundred = 0;

        DB::transaction(function () use ($labul, $entries, $tahun, $bulan, &$belowHundred) {
            CutiLabulEntry::where('labul_id', $labul->id)->delete();

            $rowsToSync = [];
            foreach ($entries as $item) {
                $nama = trim((string)($item['nama'] ?? ''));
                $norm = $this->ruleService->normalizeName($nama);
                if ($norm === '') {
                    continue;
                }

                $userId = !empty($item['user_id']) ? (int)$item['user_id'] : null;
                $user = $userId ? User::find($userId) : $this->ruleService->resolveMatchedUser($nama);
                $layanan = trim((string)($item['layanan'] ?? '')) ?: $this->ruleService->resolveUserLayanan($user);
                $kuota = $this->findOrProvisionKuota($user?->name ?: $nama, $user, $layanan, $tahun);

                $khd = max(0.0, min(100.0, round((float)($item['kehadiran_pct'] ?? 100.0), 2)));
                $ktp = max(0.0, min(100.0, round((float)($item['ketepatan_hadir_pct'] ?? 100.0), 2)));
                $late = max(0, (int)($item['total_late_minutes'] ?? 0));

                if ($khd < 100.0 || $ktp < 100.0) {
                    $belowHundred++;
                }

                CutiLabulEntry::create([
                    'labul_id'            => $labul->id,
                    'user_id'             => $user?->id ?? $kuota?->user_id,
                    'kuota_id'            => $kuota?->id,
                    'tahun'               => $tahun,
                    'bulan'               => $bulan,
                    'nama'                => $user?->name ?: $nama,
                    'norm_nama'           => $norm,
                    'username_sip'        => $this->ruleService->resolveUsernameSip($user, $nama),
                    'layanan'             => $layanan,
                    'kehadiran_pct'       => $khd,
                    'ketepatan_hadir_pct' => $ktp,
                    'total_late_minutes'  => $late,
                    'catatan'             => !empty($item['catatan']) ? trim((string)$item['catatan']) : null,
                ]);

                $rowsToSync[$norm] = [
                    'norm_nama' => $norm,
                    'user_id'   => $user?->id ?? $kuota?->user_id,
                ];
            }

            $labul->imported_nakers_count = count($rowsToSync);
            $labul->below_hundred_count = $belowHundred;
            $labul->save();

            foreach ($rowsToSync as $meta) {
                $this->recalculateNakerKuotaFromLatestLabul($meta['norm_nama'], $meta['user_id']);
            }
        });
    }

    /**
     * Sinkronkan parameter kehadiran & ketepatan hadir dari Labul terbaru ke baris CutiKuota aktif.
     */
    public function recalculateNakerKuotaFromLatestLabul(string $normNama, ?int $userId = null): void
    {
        $latest = CutiLabulEntry::query()
            ->where(function ($q) use ($normNama, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                    if ($normNama !== '') {
                        $q->orWhere('norm_nama', $normNama);
                    }
                } elseif ($normNama !== '') {
                    $q->where('norm_nama', $normNama);
                }
            })
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->first();

        $khd = $latest ? round((float)$latest->kehadiran_pct, 2) : 100.00;
        $ktp = $latest ? round((float)$latest->ketepatan_hadir_pct, 2) : 100.00;
        $late = $latest ? (int)$latest->total_late_minutes : 0;

        CutiKuota::query()
            ->where(function ($q) use ($normNama, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                    if ($normNama !== '') {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                    }
                } elseif ($normNama !== '') {
                    $q->whereRaw('LOWER(TRIM(nama)) = ?', [$normNama]);
                }
            })
            ->update([
                'kehadiran_pct'       => $khd,
                'ketepatan_hadir_pct' => $ktp,
                'total_late_minutes'  => $late,
            ]);
    }

    /**
     * Cari entri Labul terbaru sebelum bulan target pengajuan.
     */
    public function findLatestEntryBeforePeriod(string $nama, ?int $userId, int $targetYear, int $targetMonth): ?CutiLabulEntry
    {
        $normNama = $this->ruleService->normalizeName($nama);
        if ($normNama === '' && !$userId) {
            return null;
        }

        return CutiLabulEntry::query()
            ->where(function ($q) use ($normNama, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                    if ($normNama !== '') {
                        $q->orWhere('norm_nama', $normNama);
                    }
                } else {
                    $q->where('norm_nama', $normNama);
                }
            })
            ->where(function ($q) use ($targetYear, $targetMonth) {
                $q->where('tahun', '<', $targetYear)
                  ->orWhere(function ($sub) use ($targetYear, $targetMonth) {
                      $sub->where('tahun', $targetYear)->where('bulan', '<', $targetMonth);
                  });
            })
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->first();
    }

    public function getLatestLabulSummary(): ?array
    {
        $latest = CutiLabul::orderByDesc('tahun')->orderByDesc('bulan')->orderByDesc('id')->first();
        if (!$latest) {
            return null;
        }
        $monthLabel = self::MONTH_NAMES_ID[$latest->bulan] ?? (string)$latest->bulan;

        return [
            'id'                    => $latest->id,
            'title'                 => $latest->title,
            'tahun'                 => (int)$latest->tahun,
            'bulan'                 => (int)$latest->bulan,
            'label'                 => "{$monthLabel} {$latest->tahun}",
            'source_type'           => $latest->source_type,
            'imported_nakers_count' => (int)$latest->imported_nakers_count,
            'below_hundred_count'   => (int)$latest->below_hundred_count,
            'updated_at'            => $latest->updated_at?->toIso8601String(),
        ];
    }

    private function findOrProvisionKuota(string $nama, ?User $user, string $layanan, int $tahun): ?CutiKuota
    {
        $norm = $this->ruleService->normalizeName($nama);
        $kuota = CutiKuota::where('tahun', $tahun)
            ->where(function ($q) use ($user, $norm) {
                if ($user) {
                    $q->where('user_id', $user->id);
                    if ($norm !== '') {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                    }
                } elseif ($norm !== '') {
                    $q->whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            })
            ->first();

        if ($kuota) {
            return $kuota;
        }

        return $this->ruleService->ensureKuotaForNaker($nama, $user, $layanan, $tahun);
    }

    private function detectLabulHeader(array $rows): ?array
    {
        $maxScan = min(20, count($rows));
        for ($r = 0; $r < $maxScan; $r++) {
            $row = $rows[$r] ?? [];
            $colNama = null;
            $colLay = null;
            $colKhd = null;
            $colKtp = null;
            $colLate = null;
            $colNote = null;
            $labels = [];

            foreach ($row as $cIdx => $cell) {
                $txt = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$cell)));
                if ($txt === '') {
                    continue;
                }

                if ($colNama === null && (
                    $txt === 'NAMA'
                    || $txt === 'NAMA NAKER'
                    || $txt === 'NAMA AGENT'
                    || $txt === 'NAMA LENGKAP'
                    || $txt === 'AGENT'
                    || $txt === 'EMPLOYEE'
                    || str_contains($txt, 'NAMA NAKER')
                    || str_contains($txt, 'NAMA AGENT')
                )) {
                    $colNama = (int)$cIdx;
                    $labels['nama'] = $txt;
                    continue;
                }

                if ($colLay === null && in_array($txt, ['LAYANAN', 'UNIT', 'DIVISI', 'GROUP', 'JABATAN'], true)) {
                    $colLay = (int)$cIdx;
                    $labels['layanan'] = $txt;
                    continue;
                }

                if ($colKhd === null && (
                    str_contains($txt, 'KEHADIRAN')
                    || str_contains($txt, 'ATTENDANCE')
                    || $txt === 'ABSENSI'
                    || $txt === 'HADIR'
                )) {
                    $colKhd = (int)$cIdx;
                    $labels['kehadiran'] = $txt;
                    continue;
                }

                if ($colKtp === null && (
                    str_contains($txt, 'KETEPATAN')
                    || str_contains($txt, 'TEPAT WAKTU')
                    || str_contains($txt, 'PUNCTUALITY')
                    || str_contains($txt, 'ON TIME')
                    || str_contains($txt, 'ONTIME')
                )) {
                    $colKtp = (int)$cIdx;
                    $labels['ketepatan'] = $txt;
                    continue;
                }

                if ($colLate === null && (
                    str_contains($txt, 'TELAT')
                    || str_contains($txt, 'TERLAMBAT')
                    || str_contains($txt, 'LATE')
                )) {
                    $colLate = (int)$cIdx;
                    $labels['late'] = $txt;
                    continue;
                }

                if ($colNote === null && in_array($txt, ['CATATAN', 'KETERANGAN', 'NOTE', 'NOTES'], true)) {
                    $colNote = (int)$cIdx;
                    $labels['catatan'] = $txt;
                }
            }

            if ($colNama !== null && ($colKhd !== null || $colKtp !== null)) {
                return [
                    'header_row'    => $r,
                    'col_nama'      => $colNama,
                    'col_layanan'   => $colLay,
                    'col_kehadiran' => $colKhd,
                    'col_ketepatan' => $colKtp,
                    'col_late'      => $colLate,
                    'col_catatan'   => $colNote,
                    'labels'        => $labels,
                ];
            }
        }

        return null;
    }

    private function parsePercentageValue(mixed $raw, float $default = 100.0): float
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        $str = trim((string)$raw);
        if ($str === '' || $str === '-') {
            return $default;
        }
        $hasPercentSign = str_contains($str, '%');
        $cleaned = str_replace(['%', ' '], '', $str);
        $cleaned = str_replace(',', '.', $cleaned);
        if (!is_numeric($cleaned)) {
            $digits = preg_replace('/[^0-9.\-]/', '', $cleaned);
            if (!is_numeric($digits)) {
                return $default;
            }
            $cleaned = $digits;
        }
        $val = (float)$cleaned;

        // Nilai pecahan Excel (mis. 0.98 atau 1 untuk 100%) dikonversi ke skala 0..100
        if (!$hasPercentSign && $val > 0.0 && $val <= 1.0) {
            $val *= 100.0;
        }

        return max(0.0, min(100.0, round($val, 2)));
    }
}
