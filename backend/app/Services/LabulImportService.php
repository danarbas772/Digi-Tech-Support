<?php

namespace App\Services;

use App\Models\CutiKuota;
use App\Models\CutiLabul;
use App\Models\CutiLabulEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class LabulImportService
{
    public const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    private const MONTH_LOOKUP = [
        'JANUARI' => 1, 'JANUARY' => 1, 'JAN' => 1,
        'FEBRUARI' => 2, 'FEBRUARY' => 2, 'FEB' => 2,
        'MARET' => 3, 'MARCH' => 3, 'MAR' => 3,
        'APRIL' => 4, 'APR' => 4,
        'MEI' => 5, 'MAY' => 5,
        'JUNI' => 6, 'JUNE' => 6, 'JUN' => 6,
        'JULI' => 7, 'JULY' => 7, 'JUL' => 7,
        'AGUSTUS' => 8, 'AUGUST' => 8, 'AGU' => 8, 'AUG' => 8,
        'SEPTEMBER' => 9, 'SEP' => 9, 'SEPT' => 9,
        'OKTOBER' => 10, 'OCTOBER' => 10, 'OKT' => 10, 'OCT' => 10,
        'NOVEMBER' => 11, 'NOV' => 11,
        'DESEMBER' => 12, 'DECEMBER' => 12, 'DES' => 12, 'DEC' => 12,
    ];

    private const SUMMARY_ROW_NAMES = [
        'NAMA', 'NAMA PEGAWAI', 'NAMA NAKER', 'NAMA AGENT', 'TOTAL', 'TOTAL SDM',
        'TOTAL (PER TAHUN)', 'RATA-RATA', 'AVERAGE', 'PERSENTASE (%)', 'GRAND TOTAL',
    ];

    public function __construct(
        private CutiRuleService $ruleService,
        private FinalScheduleImportService $finalScheduleImportService,
    ) {}

    /**
     * Baca workbook Labul (.xlsx/.xls/.csv) secara menyeluruh dari raw cell hingga seluruh sheet yang ada,
     * mengevaluasi formula secara aman, serta mengekstrak metadata merge & format persentase untuk Preview Labul.
     *
     * @return array{sheets: array<int, array<string, mixed>>, circular_formulas: array<int, array<string, string>>}
     */
    public function readLabulWorkbook(string $filePath, string $ext = 'xlsx', bool $forceNative = false): array
    {
        $ext = strtolower(trim($ext));
        if ($ext === 'csv' || $ext === 'txt') {
            $rawSheets = $this->finalScheduleImportService->readRawSheets($filePath, 'csv');
            return [
                'sheets'            => array_map(fn($s) => $this->wrapPlainSheet($s['name'] ?? 'CSV', $s['rows'] ?? []), $rawSheets),
                'circular_formulas' => [],
            ];
        }

        if ($forceNative || !class_exists(IOFactory::class)) {
            if ($ext === 'xls') {
                throw new \InvalidArgumentException(
                    'Format .xls lawas membutuhkan pustaka PhpSpreadsheet di server. Silakan simpan ulang sebagai .xlsx atau .csv.'
                );
            }
            return $this->readLabulWorkbookNative($filePath);
        }

        try {
            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadDataOnly(false);
            $spreadsheet = $reader->load($filePath);
        } catch (\Throwable $e) {
            if ($ext !== 'xls') {
                return $this->readLabulWorkbookNative($filePath);
            }
            throw $e;
        }

        $sheets = [];
        $circularFormulas = [];

        try {
            foreach ($spreadsheet->getAllSheets() as $ws) {
                $sheetName = $ws->getTitle();
                $hRow = min(2500, max(1, (int)$ws->getHighestDataRow()));
                $hCol = min(80, max(1, (int)Coordinate::columnIndexFromString($ws->getHighestDataColumn())));

                if ($hRow < 2 && $hCol < 2) {
                    continue;
                }

                $merges = [];
                foreach ($ws->getMergeCells() as $mergeRange) {
                    try {
                        [$startCoord, $endCoord] = Coordinate::splitRange($mergeRange)[0] ?? [null, null];
                        if (!$startCoord || !$endCoord) {
                            continue;
                        }
                        [$sc, $sr] = Coordinate::coordinateFromString($startCoord);
                        [$ec, $er] = Coordinate::coordinateFromString($endCoord);
                        $sColIdx = Coordinate::columnIndexFromString($sc) - 1;
                        $eColIdx = Coordinate::columnIndexFromString($ec) - 1;
                        $sRowIdx = (int)$sr - 1;
                        $eRowIdx = (int)$er - 1;
                        if ($sRowIdx < $hRow && $sColIdx < $hCol) {
                            $merges[] = [
                                'range'     => $mergeRange,
                                'start_row' => $sRowIdx,
                                'start_col' => $sColIdx,
                                'end_row'   => min($hRow - 1, $eRowIdx),
                                'end_col'   => min($hCol - 1, $eColIdx),
                            ];
                        }
                    } catch (\Throwable) {
                        // Abaikan range merge yang tidak valid
                    }
                }

                $rows = [];
                $formulas = [];
                $percentCellsByCol = [];
                $percentCellsByRow = [];
                $numericCountByCol = [];
                $numericCountByRow = [];
                $allPercentCoords = [];

                for ($r = 1; $r <= $hRow; $r++) {
                    $rowArr = [];
                    $rIdx = $r - 1;
                    for ($c = 1; $c <= $hCol; $c++) {
                        $cIdx = $c - 1;
                        $colLetter = Coordinate::stringFromColumnIndex($c);
                        $coord = $colLetter . $r;
                        $cell = $ws->getCell($coord);

                        $eval = $this->evaluateCellValue($cell, $coord, $sheetName, $circularFormulas);
                        $val = $eval['value'];
                        if ($eval['formula'] !== null) {
                            $formulas["{$rIdx}:{$cIdx}"] = $eval['formula'];
                        }

                        $numFmt = (string)$cell->getStyle()->getNumberFormat()->getFormatCode();
                        if ($val instanceof \DateTimeInterface) {
                            $val = $val->format('Y-m-d');
                        } elseif (is_numeric($val) && $this->isDateNumberFormat($numFmt)) {
                            try {
                                $val = ExcelDate::excelToDateTimeObject((float)$val)->format('Y-m-d');
                            } catch (\Throwable) {
                                // Pertahankan nilai numerik jika konversi serial tanggal gagal
                            }
                        }

                        if (is_numeric($val)) {
                            $numericCountByCol[$cIdx] = ($numericCountByCol[$cIdx] ?? 0) + 1;
                            $numericCountByRow[$rIdx] = ($numericCountByRow[$rIdx] ?? 0) + 1;
                            if (str_contains($numFmt, '%')) {
                                $percentCellsByCol[$cIdx] = ($percentCellsByCol[$cIdx] ?? 0) + 1;
                                $percentCellsByRow[$rIdx] = ($percentCellsByRow[$rIdx] ?? 0) + 1;
                                $allPercentCoords["{$rIdx}:{$cIdx}"] = true;
                            }
                        }

                        $rowArr[] = $val;
                    }
                    $rows[] = $rowArr;
                }

                $pctMeta = $this->buildPercentMeta(
                    $percentCellsByCol,
                    $numericCountByCol,
                    $percentCellsByRow,
                    $numericCountByRow,
                    $allPercentCoords
                );

                $sheets[] = [
                    'name'                => $sheetName,
                    'row_count'           => count($rows),
                    'col_count'           => $hCol,
                    'merges'              => $merges,
                    'percent_cols'        => $pctMeta['percent_cols'],
                    'percent_rows'        => $pctMeta['percent_rows'],
                    'extra_percent_cells' => $pctMeta['extra_percent_cells'],
                    'formula_count'       => count($formulas),
                    'formulas'            => $formulas,
                    'rows'                => $rows,
                ];
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        return [
            'sheets'            => $sheets,
            'circular_formulas' => $circularFormulas,
        ];
    }

    /**
     * Parse file Labul (.xlsx/.xls/.csv) menjadi daftar baris Kehadiran & Ketepatan Hadir naker,
     * lengkap dengan preview seluruh sheet dan hasil research otomatis.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheet(
        string $filePath,
        string $ext = 'xlsx',
        ?string $layananFilter = null,
        ?string $originalFilename = null
    ): array {
        $workbook = $this->readLabulWorkbook($filePath, $ext);
        $sheets = $workbook['sheets'] ?? [];
        if (empty($sheets)) {
            throw new \InvalidArgumentException('Tidak ada sheet atau baris data yang terbaca dari file Labul.');
        }

        $periodMeta = $this->detectPeriodAndSite($sheets, $originalFilename);
        $userLookup = $this->buildUserLookupMaps();

        $targetNormLayanan = $layananFilter
            ? $this->finalScheduleImportService->normalizeLayananKey($layananFilter)
            : '';

        $parsedMap = [];
        $matchedSheet = '';
        $detectedCols = [];
        $unmatchedUsers = [];
        $matchedHeaderInfo = null;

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
                $matchedHeaderInfo = $headerInfo;
            }

            $rowCount = count($rows);
            $startRow = max($headerInfo['header_row'], $headerInfo['date_row'] ?? $headerInfo['header_row']) + 1;

            for ($r = $startRow; $r < $rowCount; $r++) {
                $row = $rows[$r] ?? [];
                $rawNama = trim((string)($row[$headerInfo['col_nama']] ?? ''));
                if ($rawNama === '' || strlen($rawNama) < 2) {
                    continue;
                }

                $upperNama = strtoupper(preg_replace('/\s+/', ' ', $rawNama));
                $col0Upper = strtoupper(trim((string)($row[0] ?? '')));
                if (in_array($upperNama, self::SUMMARY_ROW_NAMES, true) || in_array($col0Upper, self::SUMMARY_ROW_NAMES, true)) {
                    continue;
                }

                $normNama = $this->ruleService->normalizeName($rawNama);
                if ($normNama === '') {
                    continue;
                }

                $rawSip = $headerInfo['col_sip'] !== null ? trim((string)($row[$headerInfo['col_sip']] ?? '')) : '';
                $matchedUser = $this->resolveLabulMatchedUser($rawNama, $rawSip, $userLookup);

                $rawLayanan = $headerInfo['col_layanan'] !== null ? trim((string)($row[$headerInfo['col_layanan']] ?? '')) : '';
                $resolvedLayanan = $this->ruleService->resolveUserLayanan($matchedUser, $rawLayanan ?: null);

                if ($targetNormLayanan !== '') {
                    $rowLayKey = $this->finalScheduleImportService->normalizeLayananKey($resolvedLayanan);
                    if ($rowLayKey !== $targetNormLayanan) {
                        continue;
                    }
                }

                $khd = $headerInfo['col_kehadiran'] !== null
                    ? $this->parsePercentageValue($row[$headerInfo['col_kehadiran']] ?? null, 100.0)
                    : 100.0;
                $khdIncl = $headerInfo['col_kehadiran_incl_cuti'] !== null
                    ? $this->parsePercentageValue($row[$headerInfo['col_kehadiran_incl_cuti']] ?? null, $khd)
                    : $khd;
                $ktp = $headerInfo['col_ketepatan'] !== null
                    ? $this->parsePercentageValue($row[$headerInfo['col_ketepatan']] ?? null, 100.0)
                    : $khd;

                $jumlahTelat = $this->parseIntMetric($row, $headerInfo['col_jumlah_telat'] ?? $headerInfo['col_late']);
                $late = $headerInfo['col_late'] !== null
                    ? $this->parseIntMetric($row, $headerInfo['col_late'])
                    : $jumlahTelat;

                $ketTelat = $this->cleanNoteCell($headerInfo['col_ket_telat'] !== null ? ($row[$headerInfo['col_ket_telat']] ?? null) : null);
                $ketSakitCtd = $this->cleanNoteCell($headerInfo['col_ket_sakit_ctd'] !== null ? ($row[$headerInfo['col_ket_sakit_ctd']] ?? null) : null);
                $rawCatatan = $this->cleanNoteCell($headerInfo['col_catatan'] !== null ? ($row[$headerInfo['col_catatan']] ?? null) : null);

                $combinedNotes = array_filter([
                    $rawCatatan,
                    $ketTelat ? "Telat: {$ketTelat}" : null,
                    $ketSakitCtd ? "Sakit/CTD: {$ketSakitCtd}" : null,
                ]);
                $catatan = !empty($combinedNotes) ? implode(' | ', $combinedNotes) : null;

                $dailyShifts = [];
                foreach ($headerInfo['day_cols'] ?? [] as $cIdx => $dayNum) {
                    $code = strtoupper(trim((string)($row[$cIdx] ?? '')));
                    if ($code !== '') {
                        $dailyShifts[(string)$dayNum] = $code;
                    }
                }

                $eligibleCuti = ($khd >= 100.0 && $ktp >= 100.0);
                $resolvedSip = $rawSip !== '' ? strtolower($rawSip) : $this->ruleService->resolveUsernameSip($matchedUser, $rawNama);

                $totalHk = $this->parseIntMetric($row, $headerInfo['col_hk']);
                $entryRow = [
                    'nama'                          => $matchedUser?->name ?: $rawNama,
                    'raw_nama'                      => $rawNama,
                    'norm_nama'                     => $normNama,
                    'user_id'                       => $matchedUser?->id,
                    'matched_user'                  => $matchedUser !== null,
                    'username_sip'                  => $resolvedSip,
                    'layanan'                       => $resolvedLayanan,
                    'site'                          => $headerInfo['col_site'] !== null ? (trim((string)($row[$headerInfo['col_site']] ?? '')) ?: null) : $periodMeta['site'],
                    'gender'                        => $headerInfo['col_gender'] !== null ? $this->ruleService->normalizeGender((string)($row[$headerInfo['col_gender']] ?? '')) : null,
                    'level'                         => $headerInfo['col_level'] !== null ? (trim((string)($row[$headerInfo['col_level']] ?? '')) ?: null) : null,
                    'total_hari_kerja'              => $totalHk,
                    'sk_days'                       => $this->parseIntMetric($row, $headerInfo['col_sk']),
                    'iz_days'                       => $this->parseIntMetric($row, $headerInfo['col_iz']),
                    'ik_days'                       => $this->parseIntMetric($row, $headerInfo['col_ik']),
                    'al_days'                       => $this->parseIntMetric($row, $headerInfo['col_al']),
                    'cuti_days'                     => $this->parseIntMetric($row, $headerInfo['col_cuti']),
                    'ctsk_days'                     => $this->parseIntMetric($row, $headerInfo['col_ctsk']),
                    'ctd_days'                      => $this->parseIntMetric($row, $headerInfo['col_ctd']),
                    'rsgn_days'                     => $this->parseIntMetric($row, $headerInfo['col_rsgn']),
                    'tr_days'                       => $this->parseIntMetric($row, $headerInfo['col_tr']),
                    'total_tidak_masuk_tanpa_cuti'  => $this->parseIntMetric($row, $headerInfo['col_tdk_msk_tc']),
                    'total_masuk_tanpa_cuti'        => $this->parseIntMetric($row, $headerInfo['col_msk_tc']),
                    'total_tidak_masuk_dengan_cuti' => $this->parseIntMetric($row, $headerInfo['col_tdk_msk_dc']),
                    'total_masuk_dengan_cuti'       => $this->parseIntMetric($row, $headerInfo['col_msk_dc']),
                    'jumlah_telat'                  => $jumlahTelat,
                    'total_ketepatan_hadir'         => $this->parseIntMetric($row, $headerInfo['col_ketepatan_count']),
                    'kehadiran_pct'                 => $khd,
                    'kehadiran_dengan_cuti_pct'     => $khdIncl,
                    'ketepatan_hadir_pct'           => $ktp,
                    'total_late_minutes'            => $late,
                    'catatan'                       => $catatan,
                    'ket_telat'                     => $ketTelat,
                    'ket_sakit_ctd'                 => $ketSakitCtd,
                    'daily_shifts'                  => $dailyShifts,
                    'eligible_cuti_attendance'      => $eligibleCuti,
                    'eligible_req_off'              => $eligibleCuti,
                ];

                if ($matchedUser === null) {
                    $unmatchedUsers[] = [
                        'nama'             => $rawNama,
                        'username_sip'     => $resolvedSip,
                        'layanan'          => $resolvedLayanan,
                        'total_hari_kerja' => $totalHk,
                    ];
                }

                $parsedMap[$normNama] = $entryRow;
            }
        }

        if (empty($parsedMap)) {
            throw new \InvalidArgumentException(
                'Format kolom Labul tidak dikenali atau belum ada data naker. Pastikan file memiliki kolom "Nama" / "Nama Pegawai" dan "Kehadiran" / "Ketepatan Hadir".'
            );
        }

        $entries = array_values($parsedMap);
        usort($entries, fn($a, $b) => strcmp($a['nama'], $b['nama']));

        $belowHundred = count(array_filter($entries, fn($e) => !$e['eligible_cuti_attendance']));
        $layanans = collect($entries)->pluck('layanan')->filter()->unique()->sort()->values()->all();

        $researchSummary = $this->buildResearchSummary(
            $sheets,
            $entries,
            $periodMeta,
            $unmatchedUsers,
            $workbook['circular_formulas'] ?? [],
            $matchedHeaderInfo !== null
        );

        return [
            'source_sheet'     => $matchedSheet,
            'detected_columns' => $detectedCols,
            'detected_tahun'   => $periodMeta['tahun'],
            'detected_bulan'   => $periodMeta['bulan'],
            'detected_site'    => $periodMeta['site'],
            'nakers_count'     => count($entries),
            'below_hundred'    => $belowHundred,
            'full_hundred'     => count($entries) - $belowHundred,
            'layanans'         => $layanans,
            'entries'          => $entries,
            'sheets'           => $sheets,
            'research_summary' => $researchSummary,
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

        $userLookup = $this->buildUserLookupMaps();

        DB::transaction(function () use ($labul, $entries, $tahun, $bulan, $userLookup, &$belowHundred) {
            CutiLabulEntry::where('labul_id', $labul->id)->delete();

            $rowsToSync = [];
            foreach ($entries as $item) {
                $nama = trim((string)($item['nama'] ?? ''));
                $rawNama = trim((string)($item['raw_nama'] ?? $nama));
                $sipInput = trim((string)($item['username_sip'] ?? ''));
                $norm = $this->ruleService->normalizeName($nama);
                if ($norm === '') {
                    continue;
                }

                $userId = !empty($item['user_id']) ? (int)$item['user_id'] : null;
                $user = $userId
                    ? User::find($userId)
                    : $this->resolveLabulMatchedUser($rawNama ?: $nama, $sipInput, $userLookup);

                $canonicalName = $user?->name ?: $nama;
                $canonicalNorm = $this->ruleService->normalizeName($canonicalName);
                $layanan = trim((string)($item['layanan'] ?? '')) ?: $this->ruleService->resolveUserLayanan($user);
                $kuota = $this->findOrProvisionKuota($canonicalName, $user, $layanan, $tahun);

                $khd = max(0.0, min(100.0, round((float)($item['kehadiran_pct'] ?? 100.0), 2)));
                $khdIncl = max(0.0, min(100.0, round((float)($item['kehadiran_dengan_cuti_pct'] ?? $khd), 2)));
                $ktp = max(0.0, min(100.0, round((float)($item['ketepatan_hadir_pct'] ?? 100.0), 2)));
                $late = max(0, (int)($item['total_late_minutes'] ?? 0));

                if ($khd < 100.0 || $ktp < 100.0) {
                    $belowHundred++;
                }

                $normGender = $this->ruleService->normalizeGender($item['gender'] ?? null)
                    ?: $this->ruleService->normalizeGender($user?->gender);
                if ($kuota && $normGender !== null && $kuota->gender !== $normGender) {
                    $kuota->gender = $normGender;
                    $kuota->save();
                }

                CutiLabulEntry::create([
                    'labul_id'                      => $labul->id,
                    'user_id'                       => $user?->id ?? $kuota?->user_id,
                    'kuota_id'                      => $kuota?->id,
                    'tahun'                         => $tahun,
                    'bulan'                         => $bulan,
                    'nama'                          => $canonicalName,
                    'norm_nama'                     => $canonicalNorm,
                    'username_sip'                  => $sipInput !== '' ? strtolower($sipInput) : $this->ruleService->resolveUsernameSip($user, $canonicalName),
                    'layanan'                       => $layanan,
                    'site'                          => !empty($item['site']) ? trim((string)$item['site']) : $labul->site,
                    'gender'                        => $normGender,
                    'level'                         => !empty($item['level']) ? trim((string)$item['level']) : null,
                    'total_hari_kerja'              => max(0, (int)($item['total_hari_kerja'] ?? 0)),
                    'sk_days'                       => max(0, (int)($item['sk_days'] ?? 0)),
                    'iz_days'                       => max(0, (int)($item['iz_days'] ?? 0)),
                    'ik_days'                       => max(0, (int)($item['ik_days'] ?? 0)),
                    'al_days'                       => max(0, (int)($item['al_days'] ?? 0)),
                    'cuti_days'                     => max(0, (int)($item['cuti_days'] ?? 0)),
                    'ctsk_days'                     => max(0, (int)($item['ctsk_days'] ?? 0)),
                    'ctd_days'                      => max(0, (int)($item['ctd_days'] ?? 0)),
                    'rsgn_days'                     => max(0, (int)($item['rsgn_days'] ?? 0)),
                    'tr_days'                       => max(0, (int)($item['tr_days'] ?? 0)),
                    'total_tidak_masuk_tanpa_cuti'  => max(0, (int)($item['total_tidak_masuk_tanpa_cuti'] ?? 0)),
                    'total_masuk_tanpa_cuti'        => max(0, (int)($item['total_masuk_tanpa_cuti'] ?? 0)),
                    'total_tidak_masuk_dengan_cuti' => max(0, (int)($item['total_tidak_masuk_dengan_cuti'] ?? 0)),
                    'total_masuk_dengan_cuti'       => max(0, (int)($item['total_masuk_dengan_cuti'] ?? 0)),
                    'jumlah_telat'                  => max(0, (int)($item['jumlah_telat'] ?? 0)),
                    'total_ketepatan_hadir'         => max(0, (int)($item['total_ketepatan_hadir'] ?? 0)),
                    'kehadiran_pct'                 => $khd,
                    'kehadiran_dengan_cuti_pct'     => $khdIncl,
                    'ketepatan_hadir_pct'           => $ktp,
                    'total_late_minutes'            => $late,
                    'catatan'                       => !empty($item['catatan']) ? trim((string)$item['catatan']) : null,
                    'ket_telat'                     => !empty($item['ket_telat']) ? trim((string)$item['ket_telat']) : null,
                    'ket_sakit_ctd'                 => !empty($item['ket_sakit_ctd']) ? trim((string)$item['ket_sakit_ctd']) : null,
                    'daily_shifts'                  => !empty($item['daily_shifts']) && is_array($item['daily_shifts']) ? $item['daily_shifts'] : null,
                ]);

                $syncKey = $user?->id ? ('u-' . $user->id) : ('n-' . $canonicalNorm);
                $rowsToSync[$syncKey] = [
                    'norm_nama' => $canonicalNorm,
                    'raw_norm'  => $this->ruleService->normalizeName($rawNama),
                    'user_id'   => $user?->id ?? $kuota?->user_id,
                ];
            }

            $labul->imported_nakers_count = count($rowsToSync);
            $labul->below_hundred_count = $belowHundred;
            $labul->save();

            foreach ($rowsToSync as $meta) {
                $this->recalculateNakerKuotaFromLatestLabul($meta['norm_nama'], $meta['user_id'], $meta['raw_norm']);
            }
        });
    }

    /**
     * Sinkronkan parameter kehadiran & ketepatan hadir dari Labul terbaru ke baris CutiKuota aktif.
     */
    public function recalculateNakerKuotaFromLatestLabul(string $normNama, ?int $userId = null, ?string $altNormNama = null): void
    {
        $namesToMatch = array_values(array_unique(array_filter([$normNama, $altNormNama])));

        $latest = CutiLabulEntry::query()
            ->where(function ($q) use ($namesToMatch, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                    if (!empty($namesToMatch)) {
                        $q->orWhereIn('norm_nama', $namesToMatch);
                    }
                } elseif (!empty($namesToMatch)) {
                    $q->whereIn('norm_nama', $namesToMatch);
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
            ->where(function ($q) use ($namesToMatch, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                    foreach ($namesToMatch as $nm) {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$nm]);
                    }
                } else {
                    foreach ($namesToMatch as $idx => $nm) {
                        if ($idx === 0) {
                            $q->whereRaw('LOWER(TRIM(nama)) = ?', [$nm]);
                        } else {
                            $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$nm]);
                        }
                    }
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

    /**
     * Ambil peta entri Labul terbaru per naker sebelum bulan target pengajuan (tanpa N+1 query).
     *
     * @return array{by_user_id: array<int, CutiLabulEntry>, by_norm_nama: array<string, CutiLabulEntry>}
     */
    public function getLatestEntriesMapBeforePeriod(int $targetYear, int $targetMonth): array
    {
        $rows = CutiLabulEntry::query()
            ->where(function ($q) use ($targetYear, $targetMonth) {
                $q->where('tahun', '<', $targetYear)
                  ->orWhere(function ($sub) use ($targetYear, $targetMonth) {
                      $sub->where('tahun', $targetYear)->where('bulan', '<', $targetMonth);
                  });
            })
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->get();

        $byUserId = [];
        $byNorm = [];
        foreach ($rows as $row) {
            if ($row->user_id && !isset($byUserId[(int)$row->user_id])) {
                $byUserId[(int)$row->user_id] = $row;
            }
            $norm = trim((string)$row->norm_nama);
            if ($norm !== '' && !isset($byNorm[$norm])) {
                $byNorm[$norm] = $row;
            }
        }

        return [
            'by_user_id'   => $byUserId,
            'by_norm_nama' => $byNorm,
        ];
    }

    /**
     * Pilih entri Labul periode acuan untuk sebuah CutiKuota secara identik dengan findLatestEntryBeforePeriod.
     */
    public function pickEntryForKuota(CutiKuota $kuota, array $entriesMap): ?CutiLabulEntry
    {
        $candByUser = ($kuota->user_id && isset($entriesMap['by_user_id'][(int)$kuota->user_id]))
            ? $entriesMap['by_user_id'][(int)$kuota->user_id]
            : null;
        $norm = $this->ruleService->normalizeName((string)$kuota->nama);
        $candByNorm = ($norm !== '' && isset($entriesMap['by_norm_nama'][$norm]))
            ? $entriesMap['by_norm_nama'][$norm]
            : null;

        if ($candByUser && $candByNorm) {
            $keyU = [(int)$candByUser->tahun, (int)$candByUser->bulan, (int)$candByUser->id];
            $keyN = [(int)$candByNorm->tahun, (int)$candByNorm->bulan, (int)$candByNorm->id];
            return $keyU >= $keyN ? $candByUser : $candByNorm;
        }

        return $candByUser ?? $candByNorm;
    }

    public function getLatestLabulSummaryBeforePeriod(int $targetYear, int $targetMonth): ?array
    {
        $labul = CutiLabul::query()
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

        return $this->formatLabulSummary($labul);
    }

    public function getLatestLabulSummary(): ?array
    {
        $latest = CutiLabul::orderByDesc('tahun')->orderByDesc('bulan')->orderByDesc('id')->first();
        return $this->formatLabulSummary($latest);
    }

    private function formatLabulSummary(?CutiLabul $labul): ?array
    {
        if (!$labul) {
            return null;
        }
        $monthLabel = self::MONTH_NAMES_ID[$labul->bulan] ?? (string)$labul->bulan;

        return [
            'id'                    => $labul->id,
            'title'                 => $labul->title,
            'tahun'                 => (int)$labul->tahun,
            'bulan'                 => (int)$labul->bulan,
            'label'                 => "{$monthLabel} {$labul->tahun}",
            'site'                  => $labul->site,
            'source_type'           => $labul->source_type,
            'imported_nakers_count' => (int)$labul->imported_nakers_count,
            'below_hundred_count'   => (int)$labul->below_hundred_count,
            'updated_at'            => $labul->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Bangun sheet preview sintetis untuk entri manual jika tidak berasal dari file Excel.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildSyntheticSheetsFromEntries(CutiLabul $labul, iterable $entries): array
    {
        $monthLabel = strtoupper(self::MONTH_NAMES_ID[$labul->bulan] ?? (string)$labul->bulan);
        $header = ['NO', 'NAMA PEGAWAI', 'USERNAME SIP', 'LAYANAN/JABATAN', '% KEHADIRAN', '% KETEPATAN HADIR', 'TELAT', 'KETERANGAN', 'STATUS CUTI'];
        $rows = [
            ['LAPORAN BULANAN KEHADIRAN & KETEPATAN HADIR'],
            ["{$monthLabel} {$labul->tahun}" . ($labul->site ? " SITE {$labul->site}" : '')],
            $header,
        ];

        $idx = 1;
        foreach ($entries as $e) {
            $khd = round((float)$e->kehadiran_pct, 2);
            $ktp = round((float)$e->ketepatan_hadir_pct, 2);
            $eligible = ($khd >= 100.0 && $ktp >= 100.0);
            $rows[] = [
                $idx++,
                $e->nama,
                $e->username_sip ?: '-',
                $e->layanan ?: '-',
                $khd / 100.0,
                $ktp / 100.0,
                (int)$e->total_late_minutes,
                $e->catatan ?: '-',
                $eligible ? 'Boleh Req OFF (100%)' : 'Hanya Cuti / No Req OFF (<100%)',
            ];
        }

        return [
            [
                'name'                => $labul->source_sheet ?: 'LABUL MANUAL',
                'row_count'           => count($rows),
                'col_count'           => count($header),
                'merges'              => [
                    ['range' => 'A1:I1', 'start_row' => 0, 'start_col' => 0, 'end_row' => 0, 'end_col' => 8],
                    ['range' => 'A2:I2', 'start_row' => 1, 'start_col' => 0, 'end_row' => 1, 'end_col' => 8],
                ],
                'percent_cols'        => [4, 5],
                'percent_rows'        => [],
                'extra_percent_cells' => [],
                'formula_count'       => 0,
                'formulas'            => [],
                'rows'                => $rows,
            ],
        ];
    }

    private function evaluateCellValue(
        mixed $cell,
        string $coord,
        string $sheetName,
        array &$circularFormulas
    ): array {
        $rawVal = $cell->getValue();
        if (!is_string($rawVal) || !str_starts_with($rawVal, '=')) {
            return ['value' => $rawVal, 'formula' => null];
        }

        // Guard self-referential circular formulas (mis. TURN OVER NEW!F17 = '=F17')
        if (strtoupper(preg_replace('/\s+/', '', $rawVal)) === '=' . strtoupper($coord)) {
            $circularFormulas[] = [
                'sheet'   => $sheetName,
                'cell'    => $coord,
                'formula' => $rawVal,
            ];
            return ['value' => null, 'formula' => $rawVal];
        }

        try {
            $calc = $cell->getCalculatedValue();
            return ['value' => $calc, 'formula' => $rawVal];
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'cyclic') !== false) {
                $circularFormulas[] = [
                    'sheet'   => $sheetName,
                    'cell'    => $coord,
                    'formula' => $rawVal,
                ];
            }
            $old = $cell->getOldCalculatedValue();
            return ['value' => $old, 'formula' => $rawVal];
        }
    }

    private function isDateNumberFormat(string $fmt): bool
    {
        if ($fmt === '' || strtoupper($fmt) === 'GENERAL') {
            return false;
        }
        $clean = preg_replace('/\[[^\]]*\]/', '', $fmt);
        return (bool)preg_match('/[ymd]/i', $clean) && !str_contains($fmt, '%');
    }

    /**
     * Ringkas koordinat persen menjadi kolom/baris dominan dan sel individual.
     *
     * @return array{percent_cols: int[], percent_rows: int[], extra_percent_cells: string[]}
     */
    private function buildPercentMeta(
        array $percentCellsByCol,
        array $numericCountByCol,
        array $percentCellsByRow,
        array $numericCountByRow,
        array $allPercentCoords
    ): array {
        $percentCols = [];
        foreach ($percentCellsByCol as $cIdx => $cnt) {
            $tot = $numericCountByCol[$cIdx] ?? 0;
            if ($tot > 0 && ($cnt / $tot) >= 0.5) {
                $percentCols[] = (int)$cIdx;
            }
        }
        sort($percentCols);
        $percentColSet = array_flip($percentCols);

        $percentRows = [];
        foreach ($percentCellsByRow as $rIdx => $cnt) {
            $tot = $numericCountByRow[$rIdx] ?? 0;
            if ($tot > 0 && ($cnt / $tot) >= 0.5 && $cnt >= 4) {
                $percentRows[] = (int)$rIdx;
            }
        }
        sort($percentRows);
        $percentRowSet = array_flip($percentRows);

        $extraPercentCells = [];
        foreach (array_keys($allPercentCoords) as $key) {
            [$rStr, $cStr] = explode(':', $key);
            if (!isset($percentColSet[(int)$cStr]) && !isset($percentRowSet[(int)$rStr])) {
                $extraPercentCells[] = $key;
            }
        }

        return [
            'percent_cols'        => $percentCols,
            'percent_rows'        => $percentRows,
            'extra_percent_cells' => $extraPercentCells,
        ];
    }

    private function indexToColLetters(int $cIdx): string
    {
        $n = $cIdx + 1;
        $letters = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    private function excelSerialToYmd(float $serial): string
    {
        if ($serial <= 0) {
            return '';
        }
        $adjustedDays = ($serial < 60) ? ($serial - 1) : $serial;
        $unixSeconds = (int)round(($adjustedDays - 25569) * 86400);
        return gmdate('Y-m-d', $unixSeconds);
    }

    /**
     * Pembaca .xlsx pure-PHP (tanpa ketergantungan PhpSpreadsheet) yang mengekstrak merges, format %, tanggal, tipe numerik, dan formula.
     *
     * @return array{sheets: array<int, array<string, mixed>>, circular_formulas: array<int, array<string, string>>}
     */
    private function readLabulWorkbookNative(string $filePath): array
    {
        $reader = $this->finalScheduleImportService->openXlsxZipReader($filePath);
        $getEntry = $reader['get'];
        $listNames = $reader['list'];
        $closer = $reader['close'];

        try {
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

            $numFmtMap = [
                0 => 'General', 1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00',
                9 => '0%', 10 => '0.00%', 14 => 'mm-dd-yy', 15 => 'd-mmm-yy',
                16 => 'd-mmm', 17 => 'mmm-yy', 18 => 'h:mm AM/PM', 19 => 'h:mm:ss AM/PM',
                20 => 'h:mm', 21 => 'h:mm:ss', 22 => 'm/d/yy h:mm',
            ];
            $xfFormats = [];
            $stylesContent = $getEntry('xl/styles.xml');
            if ($stylesContent !== null) {
                $stylesXml = @simplexml_load_string($stylesContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($stylesXml !== false) {
                    if (isset($stylesXml->numFmts->numFmt)) {
                        foreach ($stylesXml->numFmts->numFmt as $nf) {
                            $nfId = (int)($nf['numFmtId'] ?? -1);
                            if ($nfId >= 0) {
                                $numFmtMap[$nfId] = (string)($nf['formatCode'] ?? '');
                            }
                        }
                    }
                    if (isset($stylesXml->cellXfs->xf)) {
                        foreach ($stylesXml->cellXfs->xf as $xf) {
                            $nfId = (int)($xf['numFmtId'] ?? 0);
                            $xfFormats[] = $numFmtMap[$nfId] ?? '';
                        }
                    }
                }
            }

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
            }

            $sheets = [];
            $circularFormulas = [];

            foreach ($sheetEntries as $entry) {
                $wsContent = $getEntry($entry['path']);
                if ($wsContent === null) {
                    continue;
                }
                $wsXml = @simplexml_load_string($wsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wsXml === false || !isset($wsXml->sheetData->row)) {
                    continue;
                }

                $sheetName = $entry['name'];
                $merges = [];
                $maxMergeRow = 0;
                $maxMergeCol = 0;
                if (isset($wsXml->mergeCells->mergeCell)) {
                    foreach ($wsXml->mergeCells->mergeCell as $mc) {
                        $range = (string)($mc['ref'] ?? '');
                        if (!preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/i', $range, $mm)) {
                            continue;
                        }
                        $sColIdx = $this->finalScheduleImportService->colLettersToIndex($mm[1]);
                        $sRowIdx = max(0, ((int)$mm[2]) - 1);
                        $eColIdx = min(79, $this->finalScheduleImportService->colLettersToIndex($mm[3]));
                        $eRowIdx = min(2499, max(0, ((int)$mm[4]) - 1));
                        if ($sRowIdx < 2500 && $sColIdx < 80) {
                            $merges[] = [
                                'range'     => $range,
                                'start_row' => $sRowIdx,
                                'start_col' => $sColIdx,
                                'end_row'   => $eRowIdx,
                                'end_col'   => $eColIdx,
                            ];
                            $maxMergeRow = max($maxMergeRow, $eRowIdx + 1);
                            $maxMergeCol = max($maxMergeCol, $eColIdx + 1);
                        }
                    }
                }

                $rowsSparse = [];
                $maxDataRow = 0;
                $maxDataCol = $maxMergeCol;
                $formulas = [];
                $percentCellsByCol = [];
                $percentCellsByRow = [];
                $numericCountByCol = [];
                $numericCountByRow = [];
                $allPercentCoords = [];

                foreach ($wsXml->sheetData->row as $rowNode) {
                    $rIdx = isset($rowNode['r']) ? max(0, ((int)$rowNode['r']) - 1) : count($rowsSparse);
                    if ($rIdx >= 2500) {
                        break;
                    }
                    $cursor = 0;
                    foreach ($rowNode->c as $cellNode) {
                        $ref = (string)($cellNode['r'] ?? '');
                        if ($ref !== '' && preg_match('/^([A-Z]+)(\d+)$/i', $ref, $cm)) {
                            $cIdx = $this->finalScheduleImportService->colLettersToIndex($cm[1]);
                            $coord = strtoupper($ref);
                        } else {
                            $cIdx = $cursor;
                            $coord = $this->indexToColLetters($cIdx) . ($rIdx + 1);
                        }
                        $cursor = $cIdx + 1;
                        if ($cIdx >= 80) {
                            continue;
                        }

                        $formulaRaw = isset($cellNode->f) ? trim((string)$cellNode->f) : '';
                        $formulaStr = $formulaRaw !== '' ? ('=' . $formulaRaw) : null;
                        $isCircularSelf = false;
                        if ($formulaStr !== null) {
                            $formulas["{$rIdx}:{$cIdx}"] = $formulaStr;
                            if (strtoupper(preg_replace('/\s+/', '', $formulaStr)) === '=' . strtoupper($coord)) {
                                $isCircularSelf = true;
                                $circularFormulas[] = [
                                    'sheet'   => $sheetName,
                                    'cell'    => $coord,
                                    'formula' => $formulaStr,
                                ];
                            }
                        }

                        $type = (string)($cellNode['t'] ?? '');
                        $rawV = isset($cellNode->v) ? (string)$cellNode->v : null;
                        $val = null;
                        if ($isCircularSelf) {
                            $val = null;
                        } elseif ($type === 's' && $rawV !== null && $rawV !== '') {
                            $val = $sharedStrings[(int)$rawV] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cellNode->is->t)) {
                                $val = (string)$cellNode->is->t;
                            } elseif (isset($cellNode->is->r)) {
                                $val = '';
                                foreach ($cellNode->is->r as $run) {
                                    $val .= (string)($run->t ?? '');
                                }
                            }
                        } elseif ($type === 'b' && $rawV !== null) {
                            $val = ($rawV === '1') ? 'TRUE' : 'FALSE';
                        } elseif ($type === 'e') {
                            $val = null;
                        } elseif ($type === 'str') {
                            $val = $rawV;
                        } elseif ($rawV !== null && $rawV !== '') {
                            if (is_numeric($rawV)) {
                                $val = (str_contains($rawV, '.') || stripos($rawV, 'e') !== false)
                                    ? (float)$rawV
                                    : (int)$rawV;
                            } else {
                                $val = $rawV;
                            }
                        }

                        $xfIdx = isset($cellNode['s']) ? (int)$cellNode['s'] : -1;
                        $numFmt = ($xfIdx >= 0 && isset($xfFormats[$xfIdx])) ? $xfFormats[$xfIdx] : '';
                        if (is_numeric($val) && $this->isDateNumberFormat($numFmt)) {
                            $ymd = $this->excelSerialToYmd((float)$val);
                            if ($ymd !== '') {
                                $val = $ymd;
                            }
                        }

                        if (is_numeric($val)) {
                            $numericCountByCol[$cIdx] = ($numericCountByCol[$cIdx] ?? 0) + 1;
                            $numericCountByRow[$rIdx] = ($numericCountByRow[$rIdx] ?? 0) + 1;
                            if (str_contains($numFmt, '%')) {
                                $percentCellsByCol[$cIdx] = ($percentCellsByCol[$cIdx] ?? 0) + 1;
                                $percentCellsByRow[$rIdx] = ($percentCellsByRow[$rIdx] ?? 0) + 1;
                                $allPercentCoords["{$rIdx}:{$cIdx}"] = true;
                            }
                        }

                        if (($val !== null && $val !== '') || $formulaStr !== null) {
                            $maxDataRow = max($maxDataRow, $rIdx + 1);
                            $maxDataCol = max($maxDataCol, $cIdx + 1);
                        }
                        if (!isset($rowsSparse[$rIdx])) {
                            $rowsSparse[$rIdx] = [];
                        }
                        $rowsSparse[$rIdx][$cIdx] = $val;
                    }
                }

                $hRow = max($maxDataRow, $maxMergeRow);
                $hCol = max(1, $maxDataCol);
                if ($hRow < 2 && $hCol < 2) {
                    continue;
                }

                foreach ($merges as &$mItem) {
                    $mItem['end_row'] = min($hRow - 1, $mItem['end_row']);
                    $mItem['end_col'] = min($hCol - 1, $mItem['end_col']);
                }
                unset($mItem);

                $denseRows = [];
                for ($rIdx = 0; $rIdx < $hRow; $rIdx++) {
                    $rowArr = [];
                    $srcRow = $rowsSparse[$rIdx] ?? [];
                    for ($cIdx = 0; $cIdx < $hCol; $cIdx++) {
                        $rowArr[] = $srcRow[$cIdx] ?? null;
                    }
                    $denseRows[] = $rowArr;
                }

                $pctMeta = $this->buildPercentMeta(
                    $percentCellsByCol,
                    $numericCountByCol,
                    $percentCellsByRow,
                    $numericCountByRow,
                    $allPercentCoords
                );

                $sheets[] = [
                    'name'                => $sheetName,
                    'row_count'           => count($denseRows),
                    'col_count'           => $hCol,
                    'merges'              => $merges,
                    'percent_cols'        => $pctMeta['percent_cols'],
                    'percent_rows'        => $pctMeta['percent_rows'],
                    'extra_percent_cells' => $pctMeta['extra_percent_cells'],
                    'formula_count'       => count($formulas),
                    'formulas'            => $formulas,
                    'rows'                => $denseRows,
                ];
            }

            return [
                'sheets'            => $sheets,
                'circular_formulas' => $circularFormulas,
            ];
        } finally {
            if ($closer !== null) {
                $closer();
            }
        }
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     * @return array<string, mixed>
     */
    private function wrapPlainSheet(string $name, array $rows): array
    {
        $maxCol = 0;
        foreach ($rows as $row) {
            $maxCol = max($maxCol, count((array)$row));
        }

        return [
            'name'                => $name,
            'row_count'           => count($rows),
            'col_count'           => $maxCol,
            'merges'              => [],
            'percent_cols'        => [],
            'percent_rows'        => [],
            'extra_percent_cells' => [],
            'formula_count'       => 0,
            'formulas'            => [],
            'rows'                => $rows,
        ];
    }

    /**
     * @return array{tahun: ?int, bulan: ?int, site: ?string}
     */
    private function detectPeriodAndSite(array $sheets, ?string $originalFilename = null): array
    {
        $tahun = null;
        $bulan = null;
        $site = null;

        $candidates = [];
        foreach ($sheets as $sheet) {
            $rows = $sheet['rows'] ?? [];
            $limit = min(5, count($rows));
            for ($r = 0; $r < $limit; $r++) {
                foreach ($rows[$r] ?? [] as $cell) {
                    if (is_string($cell) && trim($cell) !== '') {
                        $candidates[] = trim($cell);
                    }
                }
            }
            $candidates[] = (string)($sheet['name'] ?? '');
        }
        if ($originalFilename) {
            $candidates[] = $originalFilename;
        }

        foreach ($candidates as $text) {
            $upper = strtoupper(str_replace(['_', '-', '|'], ' ', $text));
            if ($bulan === null) {
                foreach (self::MONTH_LOOKUP as $mName => $mNum) {
                    if (preg_match('/\b' . preg_quote($mName, '/') . '\b/u', $upper)) {
                        $bulan = $mNum;
                        break;
                    }
                }
            }
            if ($tahun === null && preg_match('/\b(20[2-4]\d)\b/', $upper, $ym)) {
                $tahun = (int)$ym[1];
            }
            if ($site === null && preg_match('/\bSITE[\s:]+([A-Z0-9]+)\b/', $upper, $sm)) {
                $site = trim($sm[1]);
            }
        }

        return [
            'tahun' => $tahun,
            'bulan' => $bulan,
            'site'  => $site,
        ];
    }

    /**
     * @return array{by_norm: array<string, User>, by_sip: array<string, User>, by_first_token: array<string, User|false>}
     */
    private function buildUserLookupMaps(): array
    {
        $users = User::with('roles')->get();
        $byNorm = [];
        $bySip = [];
        $byFirstToken = [];

        foreach ($users as $u) {
            if (!$this->ruleService->isOperationalNakerUser($u)) {
                continue;
            }
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $byNorm[$norm] = $u;
                $firstToken = explode(' ', $norm)[0];
                if ($firstToken !== '' && strlen($firstToken) >= 4) {
                    $byFirstToken[$firstToken] = array_key_exists($firstToken, $byFirstToken) ? false : $u;
                }
            }
            $email = strtolower(trim((string)($u->email ?? '')));
            if ($email !== '') {
                $local = trim(explode('@', $email)[0]);
                if ($local !== '') {
                    $bySip[$local] = $u;
                }
            }
        }

        return [
            'by_norm'        => $byNorm,
            'by_sip'         => $bySip,
            'by_first_token' => $byFirstToken,
        ];
    }

    private function resolveLabulMatchedUser(string $rawNama, string $rawSip, array $userLookup): ?User
    {
        $norm = $this->ruleService->normalizeName($rawNama);
        if ($norm !== '' && isset($userLookup['by_norm'][$norm])) {
            return $userLookup['by_norm'][$norm];
        }

        $sip = strtolower(trim($rawSip));
        if ($sip !== '' && isset($userLookup['by_sip'][$sip])) {
            return $userLookup['by_sip'][$sip];
        }

        if ($norm !== '') {
            $firstToken = explode(' ', $norm)[0];
            $cand = $userLookup['by_first_token'][$firstToken] ?? null;
            if ($cand instanceof User) {
                $candNorm = $this->ruleService->normalizeName($cand->name);
                // Cocokkan jika nama user di DB merupakan awalan kata utuh dari nama Labul (mis. SUPRAPTO <- SUPRAPTO LASIMIN)
                if (str_starts_with($norm, $candNorm . ' ')) {
                    return $cand;
                }
            }
        }

        return null;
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

        if (!$this->ruleService->hasOperationalLayanan($layanan) && !$this->ruleService->isOperationalNakerUser($user)) {
            return null;
        }

        return $this->ruleService->ensureKuotaForNaker($nama, $user, $layanan, $tahun);
    }

    private function detectLabulHeader(array $rows): ?array
    {
        $maxScan = min(20, count($rows));
        for ($r = 0; $r < $maxScan; $r++) {
            $row = $rows[$r] ?? [];
            $cols = [
                'col_nama'               => null,
                'col_sip'                => null,
                'col_site'               => null,
                'col_gender'             => null,
                'col_level'              => null,
                'col_layanan'            => null,
                'col_hk'                 => null,
                'col_sk'                 => null,
                'col_iz'                 => null,
                'col_ik'                 => null,
                'col_al'                 => null,
                'col_cuti'               => null,
                'col_ctsk'               => null,
                'col_ctd'                => null,
                'col_rsgn'               => null,
                'col_tr'                 => null,
                'col_tdk_msk_tc'         => null,
                'col_msk_tc'             => null,
                'col_tdk_msk_dc'         => null,
                'col_msk_dc'             => null,
                'col_jumlah_telat'       => null,
                'col_ketepatan_count'    => null,
                'col_ket_telat'          => null,
                'col_ket_sakit_ctd'      => null,
                'col_kehadiran'          => null,
                'col_kehadiran_incl_cuti'=> null,
                'col_ketepatan'          => null,
                'col_late'               => null,
                'col_catatan'            => null,
            ];
            $labels = [];

            foreach ($row as $cIdx => $cell) {
                $txt = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$cell)));
                if ($txt === '') {
                    continue;
                }
                $c = (int)$cIdx;

                if ($cols['col_nama'] === null && (
                    in_array($txt, ['NAMA', 'NAMA PEGAWAI', 'NAMA KARYAWAN', 'NAMA NAKER', 'NAMA AGENT', 'NAMA LENGKAP', 'AGENT', 'EMPLOYEE'], true)
                    || str_contains($txt, 'NAMA PEGAWAI')
                    || str_contains($txt, 'NAMA NAKER')
                    || str_contains($txt, 'NAMA AGENT')
                )) {
                    $cols['col_nama'] = $c;
                    $labels['nama'] = $txt;
                    continue;
                }

                if ($cols['col_sip'] === null && in_array($txt, ['NAMA ONLINE SYSCCA', 'USERNAME SIP', 'SIP', 'USERNAME', 'ACCOUNT'], true)) {
                    $cols['col_sip'] = $c;
                    continue;
                }
                if ($cols['col_site'] === null && in_array($txt, ['SITE', 'LOKASI'], true)) {
                    $cols['col_site'] = $c;
                    continue;
                }
                if ($cols['col_gender'] === null && in_array($txt, ['JENIS KELAMIN', 'JK', 'GENDER'], true)) {
                    $cols['col_gender'] = $c;
                    continue;
                }
                if ($cols['col_level'] === null && $txt === 'LEVEL') {
                    $cols['col_level'] = $c;
                    continue;
                }
                if ($cols['col_layanan'] === null && in_array($txt, ['LAYANAN/JABATAN', 'LAYANAN', 'UNIT', 'DIVISI', 'GROUP', 'JABATAN'], true)) {
                    $cols['col_layanan'] = $c;
                    $labels['layanan'] = $txt;
                    continue;
                }
                if ($cols['col_hk'] === null && ($txt === 'TOTAL HARI KERJA' || $txt === 'HARI KERJA')) {
                    $cols['col_hk'] = $c;
                    continue;
                }
                if ($cols['col_sk'] === null && ($txt === 'SK' || $txt === 'SAKIT')) {
                    $cols['col_sk'] = $c;
                    continue;
                }
                if ($cols['col_iz'] === null && ($txt === 'IZ' || $txt === 'IZIN')) {
                    $cols['col_iz'] = $c;
                    continue;
                }
                if ($cols['col_ik'] === null && $txt === 'IK') {
                    $cols['col_ik'] = $c;
                    continue;
                }
                if ($cols['col_al'] === null && ($txt === 'AL' || $txt === 'ALPA' || $txt === 'ALPHA')) {
                    $cols['col_al'] = $c;
                    continue;
                }
                if ($cols['col_cuti'] === null && $txt === 'CUTI') {
                    $cols['col_cuti'] = $c;
                    continue;
                }
                if ($cols['col_ctsk'] === null && $txt === 'CTSK') {
                    $cols['col_ctsk'] = $c;
                    continue;
                }
                if ($cols['col_ctd'] === null && $txt === 'CTD') {
                    $cols['col_ctd'] = $c;
                    continue;
                }
                if ($cols['col_rsgn'] === null && ($txt === 'RSGN' || $txt === 'RESIGN')) {
                    $cols['col_rsgn'] = $c;
                    continue;
                }
                if ($cols['col_tr'] === null && ($txt === 'TR' || $txt === 'TRAINING')) {
                    $cols['col_tr'] = $c;
                    continue;
                }
                if ($cols['col_tdk_msk_tc'] === null && str_contains($txt, 'TIDAK MASUK') && str_contains($txt, 'TANPA CUTI')) {
                    $cols['col_tdk_msk_tc'] = $c;
                    continue;
                }
                if ($cols['col_msk_tc'] === null && str_contains($txt, 'TOTAL MASUK') && str_contains($txt, 'TANPA CUTI')) {
                    $cols['col_msk_tc'] = $c;
                    continue;
                }
                if ($cols['col_tdk_msk_dc'] === null && str_contains($txt, 'TIDAK MASUK') && str_contains($txt, 'DENGAN CUTI')) {
                    $cols['col_tdk_msk_dc'] = $c;
                    continue;
                }
                if ($cols['col_msk_dc'] === null && str_contains($txt, 'TOTAL MASUK') && str_contains($txt, 'DENGAN CUTI')) {
                    $cols['col_msk_dc'] = $c;
                    continue;
                }
                if ($cols['col_jumlah_telat'] === null && ($txt === 'JUMLAH TELAT' || $txt === 'TOTAL TELAT')) {
                    $cols['col_jumlah_telat'] = $c;
                    continue;
                }
                if ($cols['col_ketepatan_count'] === null && $txt === 'TOTAL KETEPATAN HADIR') {
                    $cols['col_ketepatan_count'] = $c;
                    continue;
                }
                if ($cols['col_ket_telat'] === null && (str_contains($txt, 'KET. TELAT') || str_contains($txt, 'KETERANGAN TELAT'))) {
                    $cols['col_ket_telat'] = $c;
                    continue;
                }
                if ($cols['col_ket_sakit_ctd'] === null && (str_contains($txt, 'KET. SAKIT') || str_contains($txt, 'KETERANGAN SAKIT'))) {
                    $cols['col_ket_sakit_ctd'] = $c;
                    continue;
                }

                // Kehadiran (%) — prioritaskan Kehadiran Tanpa Cuti atas Dengan Cuti
                if (str_contains($txt, 'KEHADIRAN') || str_contains($txt, 'ATTENDANCE') || $txt === 'ABSENSI' || $txt === 'HADIR') {
                    if (str_contains($txt, 'DENGAN CUTI') || str_contains($txt, 'INCL CUTI')) {
                        if ($cols['col_kehadiran_incl_cuti'] === null) {
                            $cols['col_kehadiran_incl_cuti'] = $c;
                        }
                    } elseif ($cols['col_kehadiran'] === null || str_contains($txt, 'TANPA CUTI') || str_contains($txt, 'EXCL CUTI')) {
                        $cols['col_kehadiran'] = $c;
                        $labels['kehadiran'] = $txt;
                    }
                    continue;
                }

                // Ketepatan Hadir (%) — hindari tertukar dengan kolom hitungan hari TOTAL KETEPATAN HADIR
                if (
                    str_contains($txt, 'KETEPATAN')
                    || str_contains($txt, 'TEPAT WAKTU')
                    || str_contains($txt, 'PUNCTUALITY')
                    || str_contains($txt, 'ON TIME')
                    || str_contains($txt, 'ONTIME')
                ) {
                    if ($cols['col_ketepatan'] === null || str_contains($txt, '%') || str_contains($txt, 'TASE')) {
                        $cols['col_ketepatan'] = $c;
                        $labels['ketepatan'] = $txt;
                    }
                    continue;
                }

                if ($cols['col_late'] === null && (
                    str_contains($txt, 'KETERLAMBATAN')
                    || str_contains($txt, 'TELAT')
                    || str_contains($txt, 'TERLAMBAT')
                    || str_contains($txt, 'LATE')
                )) {
                    $cols['col_late'] = $c;
                    $labels['late'] = $txt;
                    continue;
                }

                if ($cols['col_catatan'] === null && in_array($txt, ['CATATAN', 'KETERANGAN', 'NOTE', 'NOTES'], true)) {
                    $cols['col_catatan'] = $c;
                    $labels['catatan'] = $txt;
                }
            }

            if ($cols['col_kehadiran'] === null && $cols['col_kehadiran_incl_cuti'] !== null) {
                $cols['col_kehadiran'] = $cols['col_kehadiran_incl_cuti'];
            }

            if ($cols['col_nama'] !== null && ($cols['col_kehadiran'] !== null || $cols['col_ketepatan'] !== null)) {
                if ($cols['col_late'] === null && $cols['col_jumlah_telat'] !== null) {
                    $cols['col_late'] = $cols['col_jumlah_telat'];
                }

                // Deteksi baris tanggal 1..31 tepat di bawah header jika format matriks harian hadir
                $dateRow = null;
                $dayCols = [];
                if (($r + 1) < count($rows)) {
                    $nextRow = $rows[$r + 1] ?? [];
                    $candidates = [];
                    foreach ($nextRow as $cIdx => $cVal) {
                        if (is_numeric($cVal) && (int)$cVal >= 1 && (int)$cVal <= 31 && (string)(int)$cVal === trim((string)$cVal)) {
                            $candidates[(int)$cIdx] = (int)$cVal;
                        }
                    }
                    if (count($candidates) >= 15) {
                        $dateRow = $r + 1;
                        $dayCols = $candidates;
                    }
                }

                return array_merge($cols, [
                    'header_row' => $r,
                    'date_row'   => $dateRow,
                    'day_cols'   => $dayCols,
                    'labels'     => $labels,
                ]);
            }
        }

        return null;
    }

    /**
     * Susun ringkasan hasil research otomatis dari seluruh sheet Labul (per naker, layanan, silang antar-sheet, & anomali).
     *
     * @return array<string, mixed>
     */
    private function buildResearchSummary(
        array $sheets,
        array $entries,
        array $periodMeta,
        array $unmatchedUsers,
        array $circularFormulas,
        bool $hasMatrixData
    ): array {
        $totalNakers = count($entries);
        $activeHkNakers = array_values(array_filter($entries, fn($e) => (int)($e['total_hari_kerja'] ?? 0) > 0));
        $zeroHkNakers = array_values(array_filter($entries, fn($e) => (int)($e['total_hari_kerja'] ?? 0) === 0));

        $eligibleCutiCount = 0;
        $blockedCutiCount = 0;
        $khdTcLt100 = 0;
        $khdDcLt100 = 0;
        $ktpLt100 = 0;
        $lateNakers = [];
        $blockedNakers = [];
        $layananGroups = [];

        $sums = [
            'total_hari_kerja' => 0, 'sk' => 0, 'iz' => 0, 'ik' => 0, 'al' => 0,
            'cuti' => 0, 'ctsk' => 0, 'ctd' => 0, 'rsgn' => 0, 'tr' => 0,
            'tdk_msk_tc' => 0, 'msk_tc' => 0, 'tdk_msk_dc' => 0, 'msk_dc' => 0,
            'telat' => 0, 'ketepatan_hadir' => 0,
        ];

        foreach ($entries as $e) {
            $khd = (float)$e['kehadiran_pct'];
            $khdIncl = (float)$e['kehadiran_dengan_cuti_pct'];
            $ktp = (float)$e['ketepatan_hadir_pct'];
            $eligible = !empty($e['eligible_cuti_attendance']);

            if ($eligible) {
                $eligibleCutiCount++;
            } else {
                $blockedCutiCount++;
                $reasons = [];
                if ((int)$e['total_hari_kerja'] === 0 && (int)$e['rsgn_days'] > 0) {
                    $reasons[] = "Resign penuh ({$e['rsgn_days']} hr)";
                } elseif ((int)$e['total_hari_kerja'] === 0) {
                    $reasons[] = 'Hari kerja 0';
                }
                if ($khd < 100.0) $reasons[] = "Kehadiran {$khd}%";
                if ($ktp < 100.0) $reasons[] = "Ketepatan {$ktp}%";

                $blockedNakers[] = [
                    'nama'                     => $e['nama'],
                    'layanan'                  => $e['layanan'],
                    'kehadiran_pct'            => $khd,
                    'kehadiran_dengan_cuti_pct'=> $khdIncl,
                    'ketepatan_hadir_pct'      => $ktp,
                    'total_hari_kerja'         => (int)$e['total_hari_kerja'],
                    'sk_days'                  => (int)$e['sk_days'],
                    'iz_days'                  => (int)$e['iz_days'],
                    'al_days'                  => (int)$e['al_days'],
                    'ctsk_days'                => (int)$e['ctsk_days'],
                    'rsgn_days'                => (int)$e['rsgn_days'],
                    'jumlah_telat'             => (int)$e['jumlah_telat'],
                    'catatan'                  => $e['catatan'],
                    'reason'                   => implode(', ', $reasons),
                ];
            }

            if ($khd < 100.0) $khdTcLt100++;
            if ($khdIncl < 100.0) $khdDcLt100++;
            if ($ktp < 100.0) $ktpLt100++;

            if ((int)$e['jumlah_telat'] > 0) {
                $lateNakers[] = [
                    'nama'                => $e['nama'],
                    'layanan'             => $e['layanan'],
                    'jumlah_telat'        => (int)$e['jumlah_telat'],
                    'ketepatan_hadir_pct' => $ktp,
                    'ket_telat'           => $e['ket_telat'] ?: ($e['catatan'] ?: '-'),
                ];
            }

            $sums['total_hari_kerja'] += (int)$e['total_hari_kerja'];
            $sums['sk'] += (int)$e['sk_days'];
            $sums['iz'] += (int)$e['iz_days'];
            $sums['ik'] += (int)$e['ik_days'];
            $sums['al'] += (int)$e['al_days'];
            $sums['cuti'] += (int)$e['cuti_days'];
            $sums['ctsk'] += (int)$e['ctsk_days'];
            $sums['ctd'] += (int)$e['ctd_days'];
            $sums['rsgn'] += (int)$e['rsgn_days'];
            $sums['tr'] += (int)$e['tr_days'];
            $sums['tdk_msk_tc'] += (int)$e['total_tidak_masuk_tanpa_cuti'];
            $sums['msk_tc'] += (int)$e['total_masuk_tanpa_cuti'];
            $sums['tdk_msk_dc'] += (int)$e['total_tidak_masuk_dengan_cuti'];
            $sums['msk_dc'] += (int)$e['total_masuk_dengan_cuti'];
            $sums['telat'] += (int)$e['jumlah_telat'];
            $sums['ketepatan_hadir'] += (int)$e['total_ketepatan_hadir'];

            $lay = $e['layanan'] ?: 'Lainnya';
            if (!isset($layananGroups[$lay])) {
                $layananGroups[$lay] = [
                    'layanan'  => $lay,
                    'total'    => 0,
                    'eligible' => 0,
                    'blocked'  => 0,
                    'sum_khd'  => 0.0,
                    'sum_ktp'  => 0.0,
                ];
            }
            $layananGroups[$lay]['total']++;
            $layananGroups[$lay][$eligible ? 'eligible' : 'blocked']++;
            $layananGroups[$lay]['sum_khd'] += $khd;
            $layananGroups[$lay]['sum_ktp'] += $ktp;
        }

        $layananBreakdown = [];
        foreach ($layananGroups as $grp) {
            $cnt = max(1, $grp['total']);
            $layananBreakdown[] = [
                'layanan'       => $grp['layanan'],
                'total'         => $grp['total'],
                'eligible'      => $grp['eligible'],
                'blocked'       => $grp['blocked'],
                'avg_kehadiran' => round($grp['sum_khd'] / $cnt, 2),
                'avg_ketepatan' => round($grp['sum_ktp'] / $cnt, 2),
            ];
        }
        usort($layananBreakdown, fn($a, $b) => strcmp($a['layanan'], $b['layanan']));

        $hkSum = $sums['total_hari_kerja'];
        $mskDcSum = $sums['msk_dc'];
        $weightedKhdTc = $hkSum > 0 ? round(($sums['msk_tc'] / $hkSum) * 100, 2) : 100.0;
        $weightedKhdDc = $hkSum > 0 ? round(($mskDcSum / $hkSum) * 100, 2) : 100.0;
        $weightedKtp = $mskDcSum > 0 ? round((($mskDcSum - $sums['telat']) / $mskDcSum) * 100, 2) : 100.0;

        $sheetsOverview = array_map(fn($s) => [
            'name'          => $s['name'],
            'row_count'     => (int)$s['row_count'],
            'col_count'     => (int)$s['col_count'],
            'formula_count' => (int)($s['formula_count'] ?? 0),
            'merged_count'  => count($s['merges'] ?? []),
        ], $sheets);

        $crossChecks = $this->runCrossSheetReconciliation($sheets, $sums, count($activeHkNakers), $periodMeta['bulan']);

        return [
            'period_detected'   => [
                'tahun' => $periodMeta['tahun'],
                'bulan' => $periodMeta['bulan'],
                'label' => ($periodMeta['bulan'] && $periodMeta['tahun'])
                    ? ((self::MONTH_NAMES_ID[$periodMeta['bulan']] ?? $periodMeta['bulan']) . ' ' . $periodMeta['tahun'])
                    : null,
                'site'  => $periodMeta['site'],
            ],
            'has_matrix_data'   => $hasMatrixData,
            'sheets_overview'   => $sheetsOverview,
            'naker_stats'       => [
                'total_nakers'                   => $totalNakers,
                'active_hk_count'                => count($activeHkNakers),
                'zero_hk_count'                  => count($zeroHkNakers),
                'eligible_cuti_count'            => $eligibleCutiCount,
                'blocked_cuti_count'             => $blockedCutiCount,
                'kehadiran_tanpa_cuti_below_100' => $khdTcLt100,
                'kehadiran_dengan_cuti_below_100'=> $khdDcLt100,
                'ketepatan_hadir_below_100'      => $ktpLt100,
                'weighted_kehadiran_pct'         => $weightedKhdTc,
                'weighted_kehadiran_cuti_pct'    => $weightedKhdDc,
                'weighted_ketepatan_pct'         => $weightedKtp,
                'sums'                           => $sums,
            ],
            'blocked_nakers'    => $blockedNakers,
            'late_nakers'       => $lateNakers,
            'zero_hk_nakers'    => array_map(fn($z) => [
                'nama'      => $z['nama'],
                'layanan'   => $z['layanan'],
                'rsgn_days' => (int)$z['rsgn_days'],
            ], $zeroHkNakers),
            'unmatched_users'   => $unmatchedUsers,
            'layanan_breakdown' => $layananBreakdown,
            'cross_checks'      => $crossChecks,
            'circular_formulas' => $circularFormulas,
        ];
    }

    /**
     * Validasi silang antara sheet utama LABUL ICONNET dengan sheet KEHADIRAN, SDM, dan TURN OVER.
     *
     * @return array<string, mixed>
     */
    private function runCrossSheetReconciliation(array $sheets, array $sums, int $activeHkCount, ?int $targetMonth): array
    {
        $kehadiranCheck = null;
        $sdmCheck = null;
        $turnoverCheck = null;
        $targetMonthUpper = $targetMonth ? strtoupper(self::MONTH_NAMES_ID[$targetMonth] ?? '') : '';

        foreach ($sheets as $sheet) {
            $nameUpper = strtoupper(trim((string)$sheet['name']));
            $rows = $sheet['rows'] ?? [];

            if (str_contains($nameUpper, 'KEHADIRAN') && $targetMonthUpper !== '') {
                foreach ($rows as $row) {
                    $bulanCell = strtoupper(trim((string)($row[1] ?? '')));
                    if ($bulanCell === $targetMonthUpper) {
                        $sheetPenugasan = (int)round((float)($row[2] ?? 0));
                        $sheetSakit = (int)round((float)($row[3] ?? 0));
                        $sheetCuti = (int)round((float)($row[7] ?? 0));
                        $sheetTelat = (int)round((float)($row[18] ?? 0));
                        $kehadiranCheck = [
                            'sheet'            => $sheet['name'],
                            'bulan'            => $row[1],
                            'hari_penugasan'   => $sheetPenugasan,
                            'labul_hari_kerja' => $sums['total_hari_kerja'],
                            'sakit_match'      => $sheetSakit === $sums['sk'],
                            'cuti_match'       => $sheetCuti === $sums['cuti'],
                            'telat_match'      => $sheetTelat === $sums['telat'],
                            'is_matched'       => ($sheetPenugasan === $sums['total_hari_kerja'] && $sheetSakit === $sums['sk'] && $sheetCuti === $sums['cuti'] && $sheetTelat === $sums['telat']),
                        ];
                        break;
                    }
                }
            } elseif (str_starts_with($nameUpper, 'SDM') && $targetMonthUpper !== '') {
                $monthColIdx = null;
                foreach (array_slice($rows, 0, 8) as $row) {
                    foreach ($row as $cIdx => $cell) {
                        if (strtoupper(trim((string)$cell)) === $targetMonthUpper) {
                            $monthColIdx = (int)$cIdx;
                            break 2;
                        }
                    }
                }
                if ($monthColIdx !== null) {
                    $sdmTotal = 0;
                    foreach ($rows as $row) {
                        $labelUpper = strtoupper(trim((string)($row[0] ?? '')));
                        if (str_contains($labelUpper, 'TOTAL')) {
                            $sdmTotal = (int)round((float)($row[$monthColIdx] ?? 0));
                            break;
                        }
                    }
                    $sdmCheck = [
                        'sheet'           => $sheet['name'],
                        'bulan'           => $targetMonthUpper,
                        'sdm_total'       => $sdmTotal,
                        'active_hk_count' => $activeHkCount,
                        'is_matched'      => $sdmTotal === $activeHkCount,
                    ];
                }
            } elseif (str_contains($nameUpper, 'TURN OVER')) {
                $eventsCount = 0;
                $monthEvents = [];
                $monthPrefix = $targetMonth ? sprintf('-%02d-', $targetMonth) : null;
                foreach ($rows as $row) {
                    $nama = trim((string)($row[10] ?? ''));
                    $type = strtoupper(trim((string)($row[13] ?? '')));
                    $tgl = trim((string)($row[14] ?? ''));
                    if ($nama !== '' && $type !== '' && $type !== 'TURN OVER') {
                        $eventsCount++;
                        if ($monthPrefix && str_contains($tgl, $monthPrefix)) {
                            $monthEvents[] = [
                                'nama'    => $nama,
                                'layanan' => trim((string)($row[11] ?? '')),
                                'type'    => $type,
                                'tanggal' => $tgl,
                            ];
                        }
                    }
                }
                $turnoverCheck = [
                    'sheet'        => $sheet['name'],
                    'total_events' => $eventsCount,
                    'month_events' => $monthEvents,
                ];
            }
        }

        return [
            'kehadiran' => $kehadiranCheck,
            'sdm'       => $sdmCheck,
            'turnover'  => $turnoverCheck,
        ];
    }

    private function parseIntMetric(array $row, ?int $colIdx): int
    {
        if ($colIdx === null || !array_key_exists($colIdx, $row)) {
            return 0;
        }
        $raw = $row[$colIdx];
        if ($raw === null || $raw === '' || trim((string)$raw) === '-') {
            return 0;
        }
        if (is_numeric($raw)) {
            return max(0, (int)round((float)$raw));
        }
        $cleaned = str_replace(',', '.', preg_replace('/[^0-9.,-]/', '', (string)$raw));
        return is_numeric($cleaned) ? max(0, (int)round((float)$cleaned)) : 0;
    }

    private function cleanNoteCell(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $txt = trim((string)$raw);
        if ($txt === '' || $txt === '-') {
            return null;
        }
        return $txt;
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
