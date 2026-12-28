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
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PaEmailImportService
{
    private const MONTH_NAMES_ID = [
        1 => 'JANUARI',
        2 => 'FEBRUARI',
        3 => 'MARET',
        4 => 'APRIL',
        5 => 'MEI',
        6 => 'JUNI',
        7 => 'JULI',
        8 => 'AGUSTUS',
        9 => 'SEPTEMBER',
        10 => 'OKTOBER',
        11 => 'NOVEMBER',
        12 => 'DESEMBER',
    ];

    /**
     * Hanya 3 indikator utama yang diimpor dari slot upload layanan Email.
     * Indikator lain (kehadiran, ketepatan, kepatuhan, pembinaan, IB, CA, FCR, kuis)
     * diabaikan karena bersumber dari slot upload masing-masing (Labul, QA, Kepatuhan, dll).
     */
    private const ALLOWED_EMAIL_CODES = [
        'auxiliary',
        'total_handling_email',
        'read_time_email',
    ];

    private const PERCENT_INDICATORS = [
        'auxiliary',
    ];

    public function __construct(private PaFormulaService $formulaService)
    {
    }

    /**
     * Dry-run parse file PA Email tanpa menyimpan ke database (untuk popup konfirmasi preview).
     */
    public function preview(
        string $filePath,
        string $originalFilename,
        int $fileSize,
        int $tahun,
        int $bulan
    ): array {
        [$parsedAgents, $sourceSheetsUsed] = $this->parseFile($filePath, $tahun, $bulan);

        $users = User::query()->orderBy('name')->get();
        $userByNorm = [];
        foreach ($users as $user) {
            $userByNorm[$this->normalizeName($user->name)] = $user;
        }

        $serviceTargetOverrides = ReportPaTarget::query()
            ->where('template_key', 'email')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->pluck('target_value', 'indicator_code')
            ->map(fn ($v) => (float) $v)
            ->all();

        $matchedUsers = [];
        $unmatchedNames = [];
        $totalValues = 0;

        foreach ($parsedAgents as $norm => $agentData) {
            $user = $userByNorm[$norm] ?? null;
            if (!$user) {
                $unmatchedNames[] = [
                    'name' => $agentData['name'],
                    'sheet' => $agentData['source_sheet'] ?? null,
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
            $isSameService = $this->formulaService->resolveTemplateKey($userLayanan) === 'email';
            $isServiceMismatch = !$isSameService;
            $matchingCodes = [];
            $comparableCount = 0;
            $matchedCountForUser = 0;

            foreach ($agentData['values'] as $code => $val) {
                if ($code === 'pembinaan' && ($val === null || $val == 0.0)) {
                    unset($allValues[$code]);
                    continue;
                }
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

            $hasCoreMatch = in_array('total_handling_email', $matchingCodes, true)
                || in_array('read_time_email', $matchingCodes, true);
            $isDuplicate = $isSameService && $comparableCount > 0 && (
                $hasCoreMatch || $matchedCountForUser === $comparableCount
            );

            $labul = CutiLabulEntry::query()
                ->where('tahun', $tahun)
                ->where('bulan', $bulan)
                ->where(function ($q) use ($user, $norm) {
                    $q->where('user_id', $user->id)
                        ->orWhere('norm_nama', $norm);
                })
                ->first();

            if ($labul) {
                $allValues['kehadiran'] = (float) $labul->kehadiran_pct;
                $allValues['ketepatan_hadir'] = (float) $labul->ketepatan_hadir_pct;
            }

            $targetOverride = null;
            $effectiveTargets = $serviceTargetOverrides;
            if (!empty($agentData['target_handling']) && $agentData['target_handling'] > 0) {
                $targetOverride = (float) round($agentData['target_handling'], 4);
                $effectiveTargets['total_handling_email'] = $targetOverride;
            }

            $paTable = $this->formulaService->buildPaTable('email', $allValues, [], $effectiveTargets);

            $matchedUsers[] = [
                'user_id' => $user->id,
                'name' => $user->name,
                'layanan' => $userLayanan !== '' ? $userLayanan : 'CSO EMAIL',
                'excel_name' => $agentData['name'],
                'source_sheet' => $agentData['source_sheet'] ?? null,
                'saved_values_count' => $valuesCount,
                'target_handling' => $targetOverride,
                'auxiliary' => $agentData['values']['auxiliary'] ?? null,
                'total_handling' => $agentData['values']['total_handling_email'] ?? null,
                'read_time' => $agentData['values']['read_time_email'] ?? null,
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
            'slot_key' => 'email',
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
     * Parse file PA Email (.xlsx / .xls / .csv), simpan nilai ke report_pa_values
     * & target khusus total_handling_email ke report_pa_user_targets, lalu catat riwayat.
     */
    public function import(
        string $filePath,
        string $originalFilename,
        int $fileSize,
        int $tahun,
        int $bulan,
        ?int $actorId = null
    ): array {
        [$parsedAgents, $sourceSheetsUsed] = $this->parseFile($filePath, $tahun, $bulan);

        // Siapkan peta user database
        $users = User::query()->orderBy('name')->get();
        $userByNorm = [];
        foreach ($users as $user) {
            $userByNorm[$this->normalizeName($user->name)] = $user;
        }

        $serviceTargetOverrides = ReportPaTarget::query()
            ->where('template_key', 'email')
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
            foreach ($parsedAgents as $norm => $agentData) {
                $user = $userByNorm[$norm] ?? null;
                if (!$user) {
                    $unmatchedNames[] = [
                        'name' => $agentData['name'],
                        'sheet' => $agentData['source_sheet'] ?? null,
                        'reason' => 'Nama tidak ditemukan pada master data akun aplikasi.',
                    ];
                    continue;
                }

                $valuesSavedForUser = 0;
                foreach ($agentData['values'] as $code => $val) {
                    if ($code === 'pembinaan') {
                        // Kosong / N/A / 0 -> hapus record agar tetap N/A (tidak masuk pembagi 97.5%)
                        if ($val === null || $val == 0.0) {
                            ReportPaValue::query()
                                ->where('user_id', $user->id)
                                ->where('tahun', $tahun)
                                ->where('bulan', $bulan)
                                ->where('indicator_code', $code)
                                ->delete();
                            continue;
                        }
                    }

                    if ($val === null) {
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
                            'value_numeric' => $val,
                            'value_text' => null,
                            'updated_by' => $actorId,
                        ]
                    );
                    $valuesSavedForUser++;
                    $savedValuesCount++;
                }

                $targetOverride = null;
                if (!empty($agentData['target_handling']) && $agentData['target_handling'] > 0) {
                    $targetOverride = (float) round($agentData['target_handling'], 4);
                    ReportPaUserTarget::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'tahun' => $tahun,
                            'bulan' => $bulan,
                            'indicator_code' => 'total_handling_email',
                        ],
                        [
                            'target_value' => $targetOverride,
                            'updated_by' => $actorId,
                        ]
                    );
                }

                // Hitung ringkasan skor PA terbaru untuk ditampilkan di response
                $labul = CutiLabulEntry::query()
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where(function ($q) use ($user, $norm) {
                        $q->where('user_id', $user->id)
                            ->orWhere('norm_nama', $norm);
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
                if ($targetOverride !== null) {
                    $effectiveTargets['total_handling_email'] = $targetOverride;
                }

                $paTable = $this->formulaService->buildPaTable('email', $allValues, [], $effectiveTargets);

                $matchedUsers[] = [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'excel_name' => $agentData['name'],
                    'source_sheet' => $agentData['source_sheet'] ?? null,
                    'saved_values_count' => $valuesSavedForUser,
                    'target_handling' => $targetOverride,
                    'auxiliary' => $agentData['values']['auxiliary'] ?? null,
                    'total_handling' => $agentData['values']['total_handling_email'] ?? null,
                    'read_time' => $agentData['values']['read_time_email'] ?? null,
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
            'slot_key' => 'email',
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
     * Muat & parse file PA Email menjadi array [$parsedAgents, $sourceSheetsUsed].
     */
    private function parseFile(string $filePath, int $tahun, int $bulan): array
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $reader = IOFactory::createReaderForFile($filePath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }

        if (method_exists($reader, 'listWorksheetInfo')) {
            $infos = $reader->listWorksheetInfo($filePath);
            $monthName = self::MONTH_NAMES_ID[$bulan] ?? '';
            $shortYear = substr((string) $tahun, -2);
            $candidates = [];

            foreach ($infos as $info) {
                $name = (string) ($info['worksheetName'] ?? '');
                $upper = strtoupper(trim($name));
                $isTargetMonthSheet = $monthName !== ''
                    && str_contains($upper, $monthName)
                    && (str_contains($upper, (string) $tahun) || str_contains($upper, $shortYear));

                if ($isTargetMonthSheet || $upper === 'REKAP DATA') {
                    $candidates[] = $name;
                } elseif (!preg_match('/^(JANUARI|FEBRUARI|MARET|APRIL|MEI|JUNI|JULI|AGUSTUS|SEPTEMBER|OKTOBER|NOVEMBER|DESEMBER)\s+\d{2,4}$/i', $upper)
                    && $upper !== 'MP'
                    && !str_starts_with($upper, 'COPY OF ')) {
                    $candidates[] = $name;
                }
            }

            if (count($candidates) > 0 && method_exists($reader, 'setLoadSheetsOnly')) {
                $reader->setLoadSheetsOnly($candidates);
            }
        }

        $spreadsheet = $reader->load($filePath);

        $parsedAgents = [];
        $sourceSheetsUsed = [];

        // 1. Prioritaskan sheet individu (visible) karena menyimpan angka desimal eksak & target per agen
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            $agentData = $this->parseIndividualSheet($sheet);
            if ($agentData !== null) {
                $norm = $this->normalizeName($agentData['name']);
                $parsedAgents[$norm] = $agentData;
                $sourceSheetsUsed[] = $sheet->getTitle();
            }
        }

        // 2. Fallback / lengkapi dari sheet rekap bulanan (mis. "NOVEMBER 26") jika ada agen aktif tanpa sheet individu
        $monthlySheet = $this->findMonthlySummarySheet($spreadsheet, $tahun, $bulan);
        if ($monthlySheet !== null) {
            $summaryAgents = $this->parseMonthlySummarySheet($monthlySheet);
            $sourceSheetsUsed[] = $monthlySheet->getTitle();
            foreach ($summaryAgents as $norm => $summaryData) {
                if (!isset($parsedAgents[$norm])) {
                    $parsedAgents[$norm] = $summaryData;
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if (count($parsedAgents) === 0) {
            throw new \RuntimeException(
                'Tidak ditemukan data PA Email yang valid pada file. Pastikan file menggunakan template PA Email (sheet individu atau sheet rekap bulanan).'
            );
        }

        return [$parsedAgents, $sourceSheetsUsed];
    }

    /**
     * Parse sheet PA individu (mis. "APRI INDIAWAN.", "RIZKY ISTIANA FITRIANI.").
     */
    private function parseIndividualSheet(Worksheet $sheet): ?array
    {
        $title = $this->getCellText($sheet->getCell('C1'));
        $headerIndikator = strtoupper($this->getCellText($sheet->getCell('B8')));
        $isIndividual = str_contains(strtoupper($title), 'PERFORMANCE APPRAISAL EMAIL')
            || str_contains($headerIndikator, 'INDIKATOR');

        if (!$isIndividual) {
            return null;
        }

        $name = $this->cleanText($this->getCellRawValue($sheet->getCell('C3')));
        if ($name === '' || $this->isErrorValue($name)) {
            return null;
        }

        $values = [];
        $targetHandling = null;
        $hasAnyActivity = false;

        for ($row = 9; $row <= 30; $row++) {
            $label = strtolower($this->cleanText($this->getCellRawValue($sheet->getCell("B{$row}"))));
            if ($label === '') {
                continue;
            }

            $code = $this->mapIndicatorLabel($label);
            if ($code === null) {
                continue;
            }

            $rawRealisasi = $this->getCellRawValue($sheet->getCell("G{$row}"));
            $rawTarget = $this->getCellRawValue($sheet->getCell("E{$row}"));

            if ($code === 'total_handling_email') {
                $targetNum = $this->toNumeric($rawTarget);
                if ($targetNum !== null && $targetNum > 0) {
                    $targetHandling = $targetNum;
                }
            }

            // Hanya impor 3 indikator utama layanan Email: Auxiliary, Total Handling Email, Read-Time
            if (!in_array($code, self::ALLOWED_EMAIL_CODES, true)) {
                continue;
            }

            $num = $this->toNumeric($rawRealisasi);
            if ($num === null) {
                continue;
            }

            if (in_array($code, self::PERCENT_INDICATORS, true)) {
                $num = $this->normalizePercent($num);
            } else {
                $num = round($num, 4);
            }

            $values[$code] = $num;
            if ($num > 0) {
                $hasAnyActivity = true;
            }
        }

        if (!$hasAnyActivity && count($values) === 0) {
            return null;
        }

        return [
            'name' => $name,
            'source_sheet' => $sheet->getTitle(),
            'target_handling' => $targetHandling,
            'values' => $values,
        ];
    }

    /**
     * Cari sheet rekap bulanan (mis. "NOVEMBER 26").
     */
    private function findMonthlySummarySheet($spreadsheet, int $tahun, int $bulan): ?Worksheet
    {
        $monthName = self::MONTH_NAMES_ID[$bulan] ?? '';
        $shortYear = substr((string) $tahun, -2);

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $upper = strtoupper(trim($sheet->getTitle()));
            if ($monthName !== '' && str_contains($upper, $monthName) && (str_contains($upper, (string) $tahun) || str_contains($upper, $shortYear))) {
                return $sheet;
            }
        }

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getSheetState() !== Worksheet::SHEETSTATE_VISIBLE) {
                continue;
            }
            $b6 = strtoupper($this->cleanText($this->getCellRawValue($sheet->getCell('B6'))));
            if (str_contains($b6, 'NAMA LENGKAP')) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Parse sheet rekap bulanan ("NOVEMBER 26") sebagai fallback.
     */
    private function parseMonthlySummarySheet(Worksheet $sheet): array
    {
        $colMap = [];
        $highestColIdx = min(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 60);

        for ($colIdx = 1; $colIdx <= $highestColIdx; $colIdx++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
            $h5 = strtolower($this->cleanText($this->getCellRawValue($sheet->getCell("{$colLetter}5"))));
            if ($h5 === '') {
                continue;
            }
            $code = $this->mapIndicatorLabel($h5);
            if ($code !== null && in_array($code, self::ALLOWED_EMAIL_CODES, true)) {
                $colMap[$code] = $colLetter;
            }
        }

        if (count($colMap) === 0) {
            return [];
        }

        $result = [];
        $highestRow = min($sheet->getHighestDataRow(), 200);

        for ($row = 7; $row <= $highestRow; $row++) {
            $name = $this->cleanText($this->getCellRawValue($sheet->getCell("B{$row}")));
            if ($name === '' || str_contains(strtoupper($name), 'RATA RATA')) {
                continue;
            }

            $values = [];
            $hasActivity = false;
            foreach ($colMap as $code => $colLetter) {
                $raw = $this->getCellRawValue($sheet->getCell("{$colLetter}{$row}"));
                $num = $this->toNumeric($raw);
                if ($code === 'pembinaan') {
                    $values[$code] = ($num !== null && $num > 0) ? $num : null;
                    continue;
                }
                if ($num === null) {
                    continue;
                }
                if (in_array($code, self::PERCENT_INDICATORS, true)) {
                    $num = $this->normalizePercent($num);
                } else {
                    $num = round($num, 4);
                }
                $values[$code] = $num;
                if ($num > 0) {
                    $hasActivity = true;
                }
            }

            // Skip baris agen non-aktif / kosong semua
            if (!$hasActivity) {
                continue;
            }

            $norm = $this->normalizeName($name);
            $result[$norm] = [
                'name' => $name,
                'source_sheet' => $sheet->getTitle(),
                'target_handling' => null,
                'values' => $values,
            ];
        }

        return $result;
    }

    private function mapIndicatorLabel(string $label): ?string
    {
        if (str_contains($label, 'kehadiran')) {
            return 'kehadiran';
        }
        if (str_contains($label, 'ketepatan hadir')) {
            return 'ketepatan_hadir';
        }
        if (str_contains($label, 'kepatuhan')) {
            return 'kepatuhan';
        }
        if (str_contains($label, 'auxiliary')) {
            return 'auxiliary';
        }
        if (str_contains($label, 'pembinaan')) {
            return 'pembinaan';
        }
        if (str_contains($label, 'interactive briefing') || preg_match('/\bib\b/', $label)) {
            return 'interactive_briefing';
        }
        if (str_contains($label, 'total handling')) {
            return 'total_handling_email';
        }
        if (str_contains($label, 'read-time') || str_contains($label, 'read time')) {
            return 'read_time_email';
        }
        if (str_contains($label, 'ca (%)') || str_contains($label, 'ca %') || preg_match('/\bca\b/', $label)) {
            return 'ca_individu';
        }
        if (str_contains($label, 'fcr')) {
            return 'fcr_individu';
        }
        if (str_contains($label, 'kuis')) {
            return 'pencapaian_kuis';
        }
        return null;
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

    private function getCellText(Cell $cell): string
    {
        return $this->cleanText($this->getCellRawValue($cell));
    }

    private function cleanText(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        return trim(preg_replace('/\s+/', ' ', (string) $val) ?? '');
    }

    private function isErrorValue(mixed $val): bool
    {
        if (!is_string($val)) {
            return false;
        }
        $u = strtoupper(trim($val));
        return str_starts_with($u, '#') && (
            str_contains($u, 'VALUE')
            || str_contains($u, 'N/A')
            || str_contains($u, 'REF')
            || str_contains($u, 'DIV/0')
            || str_contains($u, 'NAME')
        );
    }

    private function toNumeric(mixed $val): ?float
    {
        if ($val === null || $val === '' || is_bool($val)) {
            return null;
        }
        if ($this->isErrorValue($val)) {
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

    private function normalizePercent(float $num): float
    {
        // Excel menyimpan persentase sebagai desimal 0..1 (mis. 0.9965 untuk 99.65%, 1.0 untuk 100%)
        if ($num > 0 && $num <= 1.0) {
            return round($num * 100.0, 2);
        }
        return round($num, 2);
    }

    private function normalizeName(string $name): string
    {
        $clean = strtoupper(trim($name));
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
        return trim($clean);
    }
}
