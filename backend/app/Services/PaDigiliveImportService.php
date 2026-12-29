<?php

namespace App\Services;

use App\Models\CutiLabulEntry;
use App\Models\ReportPaTarget;
use App\Models\ReportPaUpload;
use App\Models\ReportPaUserTarget;
use App\Models\ReportPaValue;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PaDigiliveImportService
{
    /**
     * Hanya 2 indikator utama yang diimpor dari slot upload layanan Digilive Chat:
     * - ART    -> art_chat (Agent Respon Time Chat)
     * - TICKET -> total_handling_chat (Total Handling Digital Live Chat)
     */
    private const ALLOWED_DIGILIVE_CODES = [
        'art_chat',
        'total_handling_chat',
    ];

    /**
     * Prefix site yang umum menempel di depan kolom NAMA (mis. "SMG ANOM WIDODO").
     */
    private const SITE_PREFIXES = [
        'SMG',
        'JKT',
        'BDG',
        'SBY',
        'MDN',
        'MKS',
        'PLM',
        'BLP',
        'PKU',
        'YGY',
        'SOL',
        'MLG',
        'DPS',
    ];

    public function __construct(private PaFormulaService $formulaService)
    {
    }

    /**
     * Dry-run parse file Digilive tanpa menyimpan ke database (untuk popup konfirmasi preview).
     */
    public function preview(
        string $filePath,
        string $originalFilename,
        int $fileSize,
        int $tahun,
        int $bulan
    ): array {
        [$parsedAgents, $sourceSheetsUsed] = $this->parseFile($filePath);

        $users = User::query()->orderBy('name')->get();
        $userByNorm = [];
        foreach ($users as $user) {
            $userByNorm[$this->normalizeName($user->name)] = $user;
        }

        $serviceTargetOverrides = ReportPaTarget::query()
            ->where('template_key', 'digilive')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->pluck('target_value', 'indicator_code')
            ->map(fn ($v) => (float) $v)
            ->all();

        $matchedUsers = [];
        $unmatchedNames = [];
        $totalValues = 0;

        foreach ($parsedAgents as $agentData) {
            $user = $this->findMatchingUser($agentData['name'], $userByNorm);
            if (!$user) {
                $unmatchedNames[] = [
                    'name' => $agentData['name'],
                    'sheet' => $agentData['source_sheet'] ?? null,
                    'layanan' => $agentData['layanan'] ?? null,
                    'reason' => 'Nama tidak ditemukan pada master data akun aplikasi.',
                ];
                continue;
            }

            $valuesCount = 0;
            $existingDbValues = ReportPaValue::query()
                ->where('user_id', $user->id)
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->pluck('value_numeric', 'indicator_code')
                ->map(fn ($v) => $v !== null ? (float) $v : null)
                ->all();

            $allValues = [];
            foreach ($existingDbValues as $k => $v) {
                if ($v !== null) {
                    $allValues[$k] = $v;
                }
            }

            $userLayanan = trim((string) ($user->jabatan ?? ''));
            $upperLayanan = strtoupper($userLayanan);
            $isSameService = str_contains($upperLayanan, 'DIGILIVE') || str_contains($upperLayanan, 'LIVE CHAT');
            $isServiceMismatch = !$isSameService;
            $matchingCodes = [];
            $comparableCount = 0;
            $matchedCountForUser = 0;

            foreach ($agentData['values'] as $code => $val) {
                if ($val === null) {
                    continue;
                }
                $numVal = (float) $val;
                $allValues[$code] = $numVal;
                $valuesCount++;
                $totalValues++;

                if ($isSameService && array_key_exists($code, $existingDbValues) && $existingDbValues[$code] !== null) {
                    $comparableCount++;
                    if (abs($existingDbValues[$code] - $numVal) < 0.0001) {
                        $matchedCountForUser++;
                        $matchingCodes[] = $code;
                    }
                }
            }

            $hasCoreMatch = in_array('total_handling_chat', $matchingCodes, true)
                || in_array('art_chat', $matchingCodes, true);
            $isDuplicate = $isSameService && $comparableCount > 0 && (
                $hasCoreMatch || $matchedCountForUser === $comparableCount
            );

            $normDbName = $this->normalizeName($user->name);
            $labul = CutiLabulEntry::query()
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->where(function ($q) use ($user, $normDbName) {
                    $q->where('user_id', $user->id)
                        ->orWhere('norm_nama', $normDbName);
                })
                ->first();

            if ($labul) {
                $allValues['kehadiran'] = (float) $labul->kehadiran_pct;
                $allValues['ketepatan_hadir'] = (float) $labul->ketepatan_hadir_pct;
            }

            $effectiveTargets = $serviceTargetOverrides;
            $userTargetOverrides = ReportPaUserTarget::query()
                ->where('user_id', $user->id)
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->pluck('target_value', 'indicator_code')
                ->map(fn ($v) => (float) $v)
                ->all();
            foreach ($userTargetOverrides as $tCode => $tVal) {
                $effectiveTargets[$tCode] = $tVal;
            }

            $paTable = $this->formulaService->buildPaTable('digilive', $allValues, [], $effectiveTargets);

            $matchedUsers[] = [
                'user_id' => $user->id,
                'name' => $user->name,
                'layanan' => $userLayanan !== '' ? $userLayanan : 'CSO DIGILIVE CHAT',
                'excel_name' => $agentData['name'],
                'excel_layanan' => $agentData['layanan'] ?? null,
                'source_sheet' => $agentData['source_sheet'] ?? null,
                'saved_values_count' => $valuesCount,
                'art_chat' => $agentData['values']['art_chat'] ?? null,
                'total_handling' => $agentData['values']['total_handling_chat'] ?? null,
                'nilai_antara' => $paTable['totals']['nilai_antara'],
                'nilai_batas_bawah' => $paTable['totals']['nilai_batas_bawah'],
                'is_duplicate' => $isDuplicate,
                'duplicate_codes' => $isDuplicate ? $matchingCodes : [],
                'is_service_mismatch' => $isServiceMismatch,
            ];
        }

        $duplicateCount = count(array_filter($matchedUsers, fn ($u) => !empty($u['is_duplicate'])));
        $serviceMismatchCount = count(array_filter($matchedUsers, fn ($u) => !empty($u['is_service_mismatch'])));

        return [
            'slot_key' => 'digilive',
            'tahun' => $tahun,
            'bulan' => $bulan,
            'original_filename' => $originalFilename,
            'file_size' => $fileSize,
            'total_rows' => count($parsedAgents),
            'matched_count' => count($matchedUsers),
            'unmatched_count' => count($unmatchedNames),
            'duplicate_count' => $duplicateCount,
            'has_duplicates' => $duplicateCount > 0,
            'service_mismatch_count' => $serviceMismatchCount,
            'has_service_mismatch' => $serviceMismatchCount > 0,
            'saved_values_count' => $totalValues,
            'summary' => [
                'source_sheets' => array_values(array_unique($sourceSheetsUsed)),
                'matched_users' => $matchedUsers,
                'unmatched_names' => $unmatchedNames,
            ],
        ];
    }

    /**
     * Parse file Digilive (.xlsx / .xls / .csv), simpan art_chat & total_handling_chat
     * ke report_pa_values, lalu catat riwayat pada report_pa_uploads.
     */
    public function import(
        string $filePath,
        string $originalFilename,
        int $fileSize,
        int $tahun,
        int $bulan,
        ?int $actorId = null
    ): array {
        [$parsedAgents, $sourceSheetsUsed] = $this->parseFile($filePath);

        $users = User::query()->orderBy('name')->get();
        $userByNorm = [];
        foreach ($users as $user) {
            $userByNorm[$this->normalizeName($user->name)] = $user;
        }

        $serviceTargetOverrides = ReportPaTarget::query()
            ->where('template_key', 'digilive')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->pluck('target_value', 'indicator_code')
            ->map(fn ($v) => (float) $v)
            ->all();

        $matchedUsers = [];
        $unmatchedNames = [];
        $savedValuesCount = 0;

        DB::transaction(function () use (
            $parsedAgents,
            $userByNorm,
            $tahun,
            $bulan,
            $actorId,
            $serviceTargetOverrides,
            &$matchedUsers,
            &$unmatchedNames,
            &$savedValuesCount
        ) {
            foreach ($parsedAgents as $agentData) {
                $user = $this->findMatchingUser($agentData['name'], $userByNorm);
                if (!$user) {
                    $unmatchedNames[] = [
                        'name' => $agentData['name'],
                        'sheet' => $agentData['source_sheet'] ?? null,
                        'layanan' => $agentData['layanan'] ?? null,
                        'reason' => 'Nama tidak ditemukan pada master data akun aplikasi.',
                    ];
                    continue;
                }

                $valuesSavedForUser = 0;
                foreach ($agentData['values'] as $code => $val) {
                    if ($val === null || !in_array($code, self::ALLOWED_DIGILIVE_CODES, true)) {
                        continue;
                    }

                    ReportPaValue::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'tahun' => $tahun,
                            'bulan' => $bulan,
                            'indicator_code' => $code,
                        ],
                        [
                            'value_numeric' => (float) $val,
                            'value_text' => null,
                            'updated_by' => $actorId,
                        ]
                    );
                    $valuesSavedForUser++;
                    $savedValuesCount++;
                }

                $normDbName = $this->normalizeName($user->name);
                $labul = CutiLabulEntry::query()
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where(function ($q) use ($user, $normDbName) {
                        $q->where('user_id', $user->id)
                            ->orWhere('norm_nama', $normDbName);
                    })
                    ->first();

                $allValues = ReportPaValue::query()
                    ->where('user_id', $user->id)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->pluck('value_numeric', 'indicator_code')
                    ->map(fn ($v) => (float) $v)
                    ->all();

                if ($labul) {
                    $allValues['kehadiran'] = (float) $labul->kehadiran_pct;
                    $allValues['ketepatan_hadir'] = (float) $labul->ketepatan_hadir_pct;
                }

                $effectiveTargets = $serviceTargetOverrides;
                $userTargetOverrides = ReportPaUserTarget::query()
                    ->where('user_id', $user->id)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->pluck('target_value', 'indicator_code')
                    ->map(fn ($v) => (float) $v)
                    ->all();
                foreach ($userTargetOverrides as $tCode => $tVal) {
                    $effectiveTargets[$tCode] = $tVal;
                }

                $paTable = $this->formulaService->buildPaTable('digilive', $allValues, [], $effectiveTargets);

                $matchedUsers[] = [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'excel_name' => $agentData['name'],
                    'excel_layanan' => $agentData['layanan'] ?? null,
                    'source_sheet' => $agentData['source_sheet'] ?? null,
                    'saved_values_count' => $valuesSavedForUser,
                    'art_chat' => $agentData['values']['art_chat'] ?? null,
                    'total_handling' => $agentData['values']['total_handling_chat'] ?? null,
                    'nilai_antara' => $paTable['totals']['nilai_antara'],
                    'nilai_batas_bawah' => $paTable['totals']['nilai_batas_bawah'],
                ];
            }
        });

        $summary = [
            'source_sheets' => array_values(array_unique($sourceSheetsUsed)),
            'matched_users' => $matchedUsers,
            'unmatched_names' => $unmatchedNames,
        ];

        $upload = ReportPaUpload::create([
            'slot_key' => 'digilive',
            'tahun' => $tahun,
            'bulan' => $bulan,
            'original_filename' => $originalFilename,
            'file_size' => $fileSize,
            'status' => 'completed',
            'total_rows' => count($parsedAgents),
            'matched_count' => count($matchedUsers),
            'unmatched_count' => count($unmatchedNames),
            'saved_values_count' => $savedValuesCount,
            'summary_json' => $summary,
            'uploaded_by' => $actorId,
        ]);

        return [
            'upload' => $upload,
            'summary' => $summary,
        ];
    }

    /**
     * Baca workbook Digilive & deteksi header kolom NAMA, LAYANAN, ART, TICKET secara dinamis.
     */
    private function parseFile(string $filePath): array
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $reader = IOFactory::createReaderForFile($filePath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }

        $spreadsheet = $reader->load($filePath);
        $parsedAgents = [];
        $sourceSheetsUsed = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            $rows = $this->parseSheet($sheet);
            if (count($rows) > 0) {
                $sourceSheetsUsed[] = $sheet->getTitle();
                foreach ($rows as $row) {
                    $key = $this->normalizeName($this->stripSitePrefix($row['name']));
                    $parsedAgents[$key] = $row;
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if (count($parsedAgents) === 0) {
            throw new \RuntimeException(
                'Tidak ditemukan data Digilive yang valid pada file. Pastikan file memiliki kolom NAMA, ART, dan TICKET.'
            );
        }

        return [array_values($parsedAgents), $sourceSheetsUsed];
    }

    private function parseSheet(Worksheet $sheet): array
    {
        $highestRow = min($sheet->getHighestDataRow(), 2000);
        $highestColIdx = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 30);

        // Deteksi baris header (cari dalam 10 baris pertama)
        $headerRow = null;
        $colName = null;
        $colLayanan = null;
        $colArt = null;
        $colTicket = null;

        for ($r = 1; $r <= min(10, $highestRow); $r++) {
            $foundName = null;
            $foundLayanan = null;
            $foundArt = null;
            $foundTicket = null;

            for ($c = 1; $c <= $highestColIdx; $c++) {
                $letter = Coordinate::stringFromColumnIndex($c);
                $label = strtoupper($this->cleanText($this->getCellRawValue($sheet->getCell("{$letter}{$r}"))));
                if ($label === '') {
                    continue;
                }
                if ($foundName === null && ($label === 'NAMA' || $label === 'NAMA LENGKAP' || $label === 'NAMA AGENT' || str_starts_with($label, 'NAMA '))) {
                    $foundName = $letter;
                } elseif ($foundLayanan === null && str_contains($label, 'LAYANAN')) {
                    $foundLayanan = $letter;
                } elseif ($foundArt === null && ($label === 'ART' || str_contains($label, 'AGENT RESPON') || str_contains($label, 'RESPONSE TIME'))) {
                    $foundArt = $letter;
                } elseif ($foundTicket === null && ($label === 'TICKET' || $label === 'TIKET' || str_contains($label, 'TOTAL HANDLING'))) {
                    $foundTicket = $letter;
                }
            }

            if ($foundName !== null && ($foundArt !== null || $foundTicket !== null)) {
                $headerRow = $r;
                $colName = $foundName;
                $colLayanan = $foundLayanan;
                $colArt = $foundArt;
                $colTicket = $foundTicket;
                break;
            }
        }

        if ($headerRow === null) {
            return [];
        }

        $result = [];
        for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
            $rawName = $this->cleanText($this->getCellRawValue($sheet->getCell("{$colName}{$r}")));
            if ($rawName === '' || $this->isHeaderOrSummaryRow($rawName)) {
                continue;
            }

            $layanan = $colLayanan
                ? $this->cleanText($this->getCellRawValue($sheet->getCell("{$colLayanan}{$r}")))
                : '';

            $values = [];
            if ($colArt) {
                $artVal = $this->toNumeric($this->getCellRawValue($sheet->getCell("{$colArt}{$r}")));
                if ($artVal !== null) {
                    $values['art_chat'] = round($artVal, 4);
                }
            }
            if ($colTicket) {
                $ticketVal = $this->toNumeric($this->getCellRawValue($sheet->getCell("{$colTicket}{$r}")));
                if ($ticketVal !== null) {
                    $values['total_handling_chat'] = round($ticketVal, 4);
                }
            }

            if (count($values) === 0) {
                continue;
            }

            $result[] = [
                'name' => $rawName,
                'layanan' => $layanan !== '' ? $layanan : null,
                'source_sheet' => $sheet->getTitle(),
                'values' => $values,
            ];
        }

        return $result;
    }

    private function findMatchingUser(string $excelName, array $userByNorm): ?User
    {
        $normFull = $this->normalizeName($excelName);
        if (isset($userByNorm[$normFull])) {
            return $userByNorm[$normFull];
        }

        $stripped = $this->stripSitePrefix($excelName);
        $normStripped = $this->normalizeName($stripped);
        if ($normStripped !== '' && isset($userByNorm[$normStripped])) {
            return $userByNorm[$normStripped];
        }

        return null;
    }

    private function stripSitePrefix(string $name): string
    {
        $clean = trim($name);
        $pattern = '/^(?:' . implode('|', self::SITE_PREFIXES) . ')[\s\-_]+/i';
        return trim(preg_replace($pattern, '', $clean) ?? $clean);
    }

    private function isHeaderOrSummaryRow(string $name): bool
    {
        $u = strtoupper(trim($name));
        return in_array($u, ['NAMA', 'TOTAL', 'RATA-RATA', 'RATA RATA', 'AVERAGE', 'GRAND TOTAL'], true)
            || str_starts_with($u, 'TOTAL ')
            || str_starts_with($u, 'RATA RATA');
    }

    private function getCellRawValue(Cell $cell): mixed
    {
        if ($cell->isFormula()) {
            $old = $cell->getOldCalculatedValue();
            if ($old !== null && $old !== '') {
                return $old;
            }
            try {
                return $cell->getCalculatedValue();
            } catch (\Throwable) {
                return null;
            }
        }
        return $cell->getValue();
    }

    private function cleanText(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        return trim(preg_replace('/\s+/', ' ', (string) $val) ?? '');
    }

    private function toNumeric(mixed $val): ?float
    {
        if ($val === null || $val === '' || is_bool($val)) {
            return null;
        }
        if (is_int($val) || is_float($val)) {
            return (float) $val;
        }
        $s = strtoupper(trim((string) $val));
        if ($s === '' || $s === 'N/A' || $s === 'NA' || $s === '-') {
            return null;
        }
        $cleaned = str_replace(['%', ' '], '', str_replace(',', '.', $s));
        if (!is_numeric($cleaned)) {
            return null;
        }
        return (float) $cleaned;
    }

    private function normalizeName(string $name): string
    {
        $clean = strtoupper(trim($name));
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
        return trim($clean);
    }
}
