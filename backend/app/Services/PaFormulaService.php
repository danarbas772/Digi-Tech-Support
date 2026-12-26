<?php

namespace App\Services;

class PaFormulaService
{
    public const TARGET_PA_TOTAL = 85.00;

    /**
     * Daftar indikator per layanan yang kolom TARGET-nya dapat diubah manual
     * (per layanan maupun per akun naker pada periode tahun & bulan).
     */
    public const EDITABLE_TARGET_CODES = [
        'digilive' => ['total_handling_chat'],
        'inbound' => ['total_call'],
        'outbound' => ['handling_ticket_outbound'],
        'back_office' => ['monitoring_tiket_division', 'monitoring_eskalasi'],
        'email' => ['total_handling_email'],
    ];

    public function getEditableTargetCodes(string $templateKey): array
    {
        return self::EDITABLE_TARGET_CODES[$templateKey] ?? [];
    }

    public function getEditableTargetDefinitions(string $templateKey): array
    {
        $template = self::TEMPLATES[$templateKey] ?? null;
        if (!$template) {
            return [];
        }
        $allowed = $this->getEditableTargetCodes($templateKey);
        $defs = [];
        foreach ($template['sections'] as $section) {
            foreach ($section['items'] as $item) {
                if (in_array($item['code'], $allowed, true)) {
                    $defs[] = $item;
                }
            }
        }
        return $defs;
    }

    /**
     * Rumus & konfigurasi indikator PA per layanan.
     * Disimpan terpusat agar dapat dipakai ulang oleh Report PA, Report All PA,
     * dan proses parsing / perhitungan Upload Data Tarikan (import Excel/CSV).
     */
    private const KEDISIPLINAN_ITEMS = [
        [
            'code' => 'kehadiran',
            'no' => 1,
            'indikator' => 'Adherence To Schedule - Kehadiran',
            'satuan' => 'persen',
            'polaritas' => 'Positif',
            'target' => 100.0,
            'bobot' => 15.00,
        ],
        [
            'code' => 'ketepatan_hadir',
            'no' => 2,
            'indikator' => 'Attendance to Schedule - Ketepatan Hadir',
            'satuan' => 'persen',
            'polaritas' => 'Positif',
            'target' => 100.0,
            'bobot' => 5.00,
        ],
        [
            'code' => 'kepatuhan',
            'no' => 3,
            'indikator' => 'Kepatuhan',
            'satuan' => 'Nilai',
            'polaritas' => 'Negatif',
            'target' => 0.0,
            'bobot' => 5.00,
        ],
        [
            'code' => 'auxiliary',
            'no' => 4,
            'indikator' => 'Auxiliary',
            'satuan' => 'Persen',
            'polaritas' => 'Negatif',
            'formula_mode' => 'positive_ratio',
            'target' => 100.0,
            'bobot' => 5.00,
        ],
        [
            'code' => 'pembinaan',
            'no' => 5,
            'indikator' => 'Pelaksanaan Kegiatan Pembinaan',
            'satuan' => 'Kegiatan',
            'polaritas' => 'Positif',
            'target' => 1.0,
            'bobot' => 2.50,
            'zero_equals_bobot' => true,
        ],
        [
            'code' => 'interactive_briefing',
            'no' => 6,
            'indikator' => 'Interactive Briefing (IB)',
            'satuan' => 'Persen',
            'polaritas' => 'Positif',
            'target' => 100.0,
            'bobot' => 2.50,
        ],
    ];

    public const TEMPLATES = [
        'digilive' => [
            'key' => 'digilive',
            'label' => 'CSO DIGILIVE CHAT',
            'target_pa' => self::TARGET_PA_TOTAL,
            'sections' => [
                [
                    'key' => 'kedisiplinan',
                    'title' => 'I. Kedisiplinan',
                    'items' => self::KEDISIPLINAN_ITEMS,
                ],
                [
                    'key' => 'produktivitas',
                    'title' => 'II. Produktivitas',
                    'items' => [
                        [
                            'code' => 'total_handling_chat',
                            'no' => 7,
                            'indikator' => 'Total Handling Digital Live Chat',
                            'satuan' => 'Posting',
                            'polaritas' => 'Positif',
                            'target' => 703.0,
                            'bobot' => 25.00,
                        ],
                        [
                            'code' => 'art_chat',
                            'no' => 8,
                            'indikator' => 'Agent Respon Time Chat',
                            'satuan' => 'detik',
                            'polaritas' => 'Negatif',
                            'target' => 30.0,
                            'bobot' => 10.00,
                        ],
                    ],
                ],
                [
                    'key' => 'kinerja_layanan',
                    'title' => 'III. Kinerja Layanan',
                    'items' => [
                        [
                            'code' => 'ca_individu',
                            'no' => 9,
                            'indikator' => 'CA (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 12.50,
                        ],
                        [
                            'code' => 'fcr_individu',
                            'no' => 10,
                            'indikator' => 'FCR (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 10.00,
                        ],
                        [
                            'code' => 'pencapaian_kuis',
                            'no' => 11,
                            'indikator' => 'Pencapaian Kuis',
                            'satuan' => 'nilai',
                            'polaritas' => 'Positif',
                            'target' => 80.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
            ],
        ],

        'email' => [
            'key' => 'email',
            'label' => 'CSO EMAIL',
            'target_pa' => self::TARGET_PA_TOTAL,
            'sections' => [
                [
                    'key' => 'kedisiplinan',
                    'title' => 'I. Kedisiplinan',
                    'items' => self::KEDISIPLINAN_ITEMS,
                ],
                [
                    'key' => 'produktivitas',
                    'title' => 'II. Produktivitas',
                    'items' => [
                        [
                            'code' => 'total_handling_email',
                            'no' => 7,
                            'indikator' => 'Total Handling Email',
                            'satuan' => 'Posting',
                            'polaritas' => 'Positif',
                            'target' => 1142.0,
                            'bobot' => 25.00,
                        ],
                        [
                            'code' => 'read_time_email',
                            'no' => 8,
                            'indikator' => 'Read-Time',
                            'satuan' => 'detik',
                            'polaritas' => 'Negatif',
                            'target' => 10.0,
                            'bobot' => 10.00,
                        ],
                    ],
                ],
                [
                    'key' => 'kinerja_layanan',
                    'title' => 'III. Kinerja Layanan',
                    'items' => [
                        [
                            'code' => 'ca_individu',
                            'no' => 9,
                            'indikator' => 'CA (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 12.50,
                        ],
                        [
                            'code' => 'fcr_individu',
                            'no' => 10,
                            'indikator' => 'FCR (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 10.00,
                        ],
                        [
                            'code' => 'pencapaian_kuis',
                            'no' => 11,
                            'indikator' => 'Pencapaian Kuis',
                            'satuan' => 'nilai',
                            'polaritas' => 'Positif',
                            'target' => 80.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
            ],
        ],

        'back_office' => [
            'key' => 'back_office',
            'label' => 'CSO BACK OFFICE',
            'target_pa' => self::TARGET_PA_TOTAL,
            'sections' => [
                [
                    'key' => 'kedisiplinan',
                    'title' => 'I. Kedisiplinan',
                    'items' => self::KEDISIPLINAN_ITEMS,
                ],
                [
                    'key' => 'produktivitas',
                    'title' => 'II. Produktivitas',
                    'items' => [
                        [
                            'code' => 'monitoring_tiket_division',
                            'no' => 7,
                            'indikator' => 'Monitoring tiket Division',
                            'satuan' => 'Posting',
                            'polaritas' => 'Positif',
                            'target' => 900.0,
                            'bobot' => 15.00,
                        ],
                        [
                            'code' => 'monitoring_eskalasi',
                            'no' => 8,
                            'indikator' => 'Monitoring Eskalasi',
                            'satuan' => 'Satuan',
                            'polaritas' => 'Positif',
                            'target' => 2835.0,
                            'bobot' => 15.00,
                        ],
                        [
                            'code' => 'avg_handling_tiket',
                            'no' => 9,
                            'indikator' => 'Avg. Handling Tiket',
                            'satuan' => 'Detik',
                            'polaritas' => 'Negatif',
                            'target' => 180.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
                [
                    'key' => 'kinerja_layanan',
                    'title' => 'III. Kinerja Layanan',
                    'items' => [
                        [
                            'code' => 'ketepatan_eskalasi',
                            'no' => 10,
                            'indikator' => 'Ketepatan Eskalasi',
                            'satuan' => 'Persen',
                            'polaritas' => 'Positif',
                            'target' => 100.0,
                            'bobot' => 20.00,
                        ],
                        [
                            'code' => 'pencapaian_kuis',
                            'no' => 11,
                            'indikator' => 'Pencapaian Kuis',
                            'satuan' => 'Nilai',
                            'polaritas' => 'Positif',
                            'target' => 80.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
            ],
        ],

        'outbound' => [
            'key' => 'outbound',
            'label' => 'CSO OUTBOUND',
            'target_pa' => self::TARGET_PA_TOTAL,
            'sections' => [
                [
                    'key' => 'kedisiplinan',
                    'title' => 'I. Kedisiplinan',
                    'items' => self::KEDISIPLINAN_ITEMS,
                ],
                [
                    'key' => 'produktivitas',
                    'title' => 'II. Produktivitas',
                    'items' => [
                        [
                            'code' => 'success_outbound_ratio',
                            'no' => 7,
                            'indikator' => 'Success Outbound Call Ratio',
                            'satuan' => 'Aktivitas',
                            'display_as_pct' => true,
                            'polaritas' => 'Positif',
                            'target' => 55.0,
                            'bobot' => 10.00,
                        ],
                        [
                            'code' => 'handling_ticket_outbound',
                            'no' => 8,
                            'indikator' => 'Handling ticket (call + email)',
                            'satuan' => 'Aktivitas',
                            'polaritas' => 'Positif',
                            'target' => 683.0,
                            'bobot' => 10.00,
                        ],
                        [
                            'code' => 'monitoring_tiket_division_pct',
                            'no' => 9,
                            'indikator' => 'Monitoring Tiket Division',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 100.0,
                            'bobot' => 5.00,
                        ],
                        [
                            'code' => 'avg_outbound_handling_time',
                            'no' => 10,
                            'indikator' => 'Avg Outbound Handling Time',
                            'satuan' => 'detik',
                            'polaritas' => 'Negatif',
                            'target' => 200.0,
                            'bobot' => 10.00,
                        ],
                    ],
                ],
                [
                    'key' => 'kinerja_layanan',
                    'title' => 'III. Kinerja Layanan',
                    'items' => [
                        [
                            'code' => 'ca_individu',
                            'no' => 11,
                            'indikator' => 'CA (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 22.50,
                        ],
                        [
                            'code' => 'pencapaian_kuis',
                            'no' => 12,
                            'indikator' => 'Pencapaian Kuis',
                            'satuan' => 'nilai',
                            'polaritas' => 'Positif',
                            'target' => 80.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
            ],
        ],

        'inbound' => [
            'key' => 'inbound',
            'label' => 'CSO INBOUND',
            'target_pa' => self::TARGET_PA_TOTAL,
            'sections' => [
                [
                    'key' => 'kedisiplinan',
                    'title' => 'I. Kedisiplinan',
                    'items' => self::KEDISIPLINAN_ITEMS,
                ],
                [
                    'key' => 'produktivitas',
                    'title' => 'II. Produktivitas',
                    'items' => [
                        [
                            'code' => 'occupancy_rate',
                            'no' => 7,
                            'indikator' => 'Occupancy Rate',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 83.0,
                            'bobot' => 15.00,
                        ],
                        [
                            'code' => 'total_call',
                            'no' => 8,
                            'indikator' => 'Total Call',
                            'satuan' => 'Nilai',
                            'polaritas' => 'Positif',
                            'target' => 636.0,
                            'bobot' => 15.00,
                        ],
                        [
                            'code' => 'frekuensi_hold',
                            'no' => 9,
                            'indikator' => 'Frekuensi Hold',
                            'satuan' => 'Nilai',
                            'polaritas' => 'Negatif',
                            'target' => 692.0,
                            'bobot' => 2.50,
                        ],
                        [
                            'code' => 'durasi_hold',
                            'no' => 10,
                            'indikator' => 'Durasi Hold',
                            'satuan' => 'Detik',
                            'polaritas' => 'Negatif',
                            'target' => 120.0,
                            'bobot' => 2.50,
                        ],
                    ],
                ],
                [
                    'key' => 'kinerja_layanan',
                    'title' => 'III. Kinerja Layanan',
                    'items' => [
                        [
                            'code' => 'ca_individu',
                            'no' => 11,
                            'indikator' => 'CA (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 12.50,
                        ],
                        [
                            'code' => 'fcr_individu',
                            'no' => 12,
                            'indikator' => 'FCR (%) Individu',
                            'satuan' => 'persen',
                            'polaritas' => 'Positif',
                            'target' => 85.0,
                            'bobot' => 10.00,
                        ],
                        [
                            'code' => 'pencapaian_kuis',
                            'no' => 13,
                            'indikator' => 'Pencapaian Kuis',
                            'satuan' => 'nilai',
                            'polaritas' => 'Positif',
                            'target' => 80.0,
                            'bobot' => 7.50,
                        ],
                    ],
                ],
            ],
        ],
    ];

    /**
     * Tentukan key template PA berdasarkan layanan utama akun (tanpa menggabungkan layanan lama).
     */
    public function resolveTemplateKey(?string $layanan, ?string $jabatan = null): string
    {
        $primary = strtoupper(trim((string) $layanan));
        $source = $primary !== '' ? $primary : strtoupper(trim((string) $jabatan));

        if (str_contains($source, 'EMAIL')) {
            return 'email';
        }
        if (str_contains($source, 'BACK OFFICE') || preg_match('/\bBO\b/', $source)) {
            return 'back_office';
        }
        if (str_contains($source, 'OUTBOUND')) {
            return 'outbound';
        }
        if (str_contains($source, 'INBOUND')) {
            return 'inbound';
        }
        return 'digilive';
    }

    /**
     * Ambil seluruh definisi template & rumus PA untuk referensi API / import.
     */
    public function getTemplateCatalog(): array
    {
        return self::TEMPLATES;
    }

    /**
     * Hitung satu baris indikator PA memakai rumus standar Excel F.PA:
     * - Polaritas Positif (atau formula_mode='positive_ratio' seperti Auxiliary):
     *   nilai_antara = (realisasi / target) * bobot
     *   nilai_batas_bawah = min(max(nilai_antara, 0), bobot)
     *   feedback = realisasi >= target ? 'Sudah tercapai' : 'Belum tercapai'
     * - Indikator Pembinaan (zero_equals_bobot=true):
     *   realisasi = 0 (default tidak ada kegiatan) => nilai_antara = bobot, nilai_batas_bawah = bobot, feedback = 'Sudah tercapai'
     * - Polaritas Negatif (Kepatuhan target 0):
     *   realisasi <= 0 ? bobot : 0
     * - Polaritas Negatif (target > 0, misal Frekuensi Hold, Durasi Hold, ART):
     *   nilai_antara = bobot - (((realisasi - target) / target) * bobot)  [= (2 - realisasi / target) * bobot]
     *   nilai_batas_bawah = min(max(nilai_antara, 0), bobot)
     *   feedback = realisasi <= target ? 'Sudah tercapai' : 'Belum tercapai'
     */
    public function calculateIndicator(array $def, mixed $realisasi, ?string $source = null): array
    {
        $bobot = (float) $def['bobot'];
        $target = (float) $def['target'];
        $polaritas = (string) $def['polaritas'];
        $formulaMode = (string) ($def['formula_mode'] ?? '');
        $zeroEqualsBobot = (bool) ($def['zero_equals_bobot'] ?? false);

        $nilaiAntara = null;
        $nilaiBatasBawah = null;
        $nilaiAntaraLabel = null;
        $nilaiBatasBawahLabel = null;
        $feedback = null;
        $normalizedRealisasi = null;

        // Pembinaan kosong / 0 -> Nilai Antara & Batas Bawah ditampilkan "N/A"
        // dan tidak diikutkan ke pembagi Total Nilai PA (=SUM(...)/97.5*100)
        if ($zeroEqualsBobot && ($realisasi === null || $realisasi === '' || (is_numeric($realisasi) && (float) $realisasi == 0.0))) {
            $normalizedRealisasi = ($realisasi !== null && $realisasi !== '' && is_numeric($realisasi)) ? 0.0 : null;
            $nilaiAntara = null;
            $nilaiBatasBawah = null;
            $nilaiAntaraLabel = 'N/A';
            $nilaiBatasBawahLabel = 'N/A';
            $feedback = null;
        } elseif ($realisasi !== null && $realisasi !== '' && is_numeric($realisasi)) {
            $num = (float) $realisasi;
            $normalizedRealisasi = $num;

            if ($polaritas === 'Positif' || $formulaMode === 'positive_ratio') {
                $rawAntara = $target > 0 ? ($num / $target) * $bobot : $bobot;
                $rawBatas = min(max($rawAntara, 0.0), $bobot);
                $feedback = $num >= $target ? 'Sudah tercapai' : 'Belum tercapai';
            } else {
                if ($target <= 0) {
                    $rawAntara = $num <= 0 ? $bobot : 0.0;
                } else {
                    $rawAntara = $bobot - ((($num - $target) / $target) * $bobot);
                }
                $rawBatas = min(max($rawAntara, 0.0), $bobot);
                $feedback = $num <= $target ? 'Sudah tercapai' : 'Belum tercapai';
            }

            $nilaiAntara = round($rawAntara, 2);
            $nilaiBatasBawah = round($rawBatas, 2);
        }

        return [
            'code' => $def['code'],
            'no' => (int) $def['no'],
            'indikator' => $def['indikator'],
            'satuan' => $def['satuan'],
            'display_as_pct' => (bool) ($def['display_as_pct'] ?? false),
            'polaritas' => $polaritas,
            'formula_mode' => $formulaMode !== '' ? $formulaMode : null,
            'zero_equals_bobot' => $zeroEqualsBobot,
            'target' => $target,
            'bobot' => $bobot,
            'realisasi' => $normalizedRealisasi,
            'is_na' => $nilaiAntaraLabel === 'N/A',
            'nilai_antara' => $nilaiAntara,
            'nilai_batas_bawah' => $nilaiBatasBawah,
            'nilai_antara_label' => $nilaiAntaraLabel,
            'nilai_batas_bawah_label' => $nilaiBatasBawahLabel,
            'feedback' => $feedback,
            'source' => $source,
        ];
    }

    /**
     * Bangun struktur lengkap `pa_table` berdasarkan template layanan, nilai realisasi, dan override target.
     */
    public function buildPaTable(
        string $templateKey,
        array $valuesByCode = [],
        array $sourcesByCode = [],
        array $targetOverrides = []
    ): array {
        $template = self::TEMPLATES[$templateKey] ?? self::TEMPLATES['digilive'];
        $editableTargetCodes = $this->getEditableTargetCodes($template['key']);

        $sections = [];
        $totalBobot = 0.0;
        $activeBobot = 0.0;
        $totalNilaiAntara = 0.0;
        $totalNilaiBatasBawah = 0.0;
        $filledIndicators = 0;
        $totalIndicators = 0;
        $scoredIndicators = 0;

        foreach ($template['sections'] as $sectionDef) {
            $calculatedItems = [];
            $sectionBobot = 0.0;
            $sectionAntara = 0.0;
            $sectionBatas = 0.0;
            $sectionFilled = 0;

            foreach ($sectionDef['items'] as $itemDef) {
                $code = $itemDef['code'];
                $rawValue = $valuesByCode[$code] ?? null;
                $source = $sourcesByCode[$code] ?? null;

                $effectiveDef = $itemDef;
                if (array_key_exists($code, $targetOverrides) && $targetOverrides[$code] !== null) {
                    $effectiveDef['target'] = (float) $targetOverrides[$code];
                }

                $calc = $this->calculateIndicator($effectiveDef, $rawValue, $source);
                $calc['editable_target'] = in_array($code, $editableTargetCodes, true);
                $calc['default_target'] = (float) $itemDef['target'];
                $calculatedItems[] = $calc;

                $totalIndicators++;
                $sectionBobot += (float) $calc['bobot'];
                $totalBobot += (float) $calc['bobot'];

                // Pembinaan yang kosong / 0 tidak dihitung ke penyebut (sesuai Excel /97.5*100)
                $excludedFromDenominator = !empty($calc['zero_equals_bobot'])
                    && ($calc['realisasi'] === null || (float) $calc['realisasi'] == 0.0);
                if (!$excludedFromDenominator) {
                    $activeBobot += (float) $calc['bobot'];
                }

                if ($calc['nilai_antara'] !== null) {
                    $sectionAntara += (float) $calc['nilai_antara'];
                    $totalNilaiAntara += (float) $calc['nilai_antara'];
                    $scoredIndicators++;
                }
                if ($calc['nilai_batas_bawah'] !== null) {
                    $sectionBatas += (float) $calc['nilai_batas_bawah'];
                    $totalNilaiBatasBawah += (float) $calc['nilai_batas_bawah'];
                }
                if ($calc['realisasi'] !== null && !$excludedFromDenominator) {
                    $sectionFilled++;
                    $filledIndicators++;
                }
            }

            $sections[] = [
                'key' => $sectionDef['key'],
                'title' => $sectionDef['title'],
                'items' => $calculatedItems,
                'subtotal_bobot' => round($sectionBobot, 2),
                'subtotal_nilai_antara' => $sectionFilled > 0 ? round($sectionAntara, 2) : null,
                'subtotal_nilai_batas_bawah' => $sectionFilled > 0 ? round($sectionBatas, 2) : null,
                'filled_count' => $sectionFilled,
                'total_count' => count($calculatedItems),
            ];
        }

        $finalAntara = null;
        $finalBatas = null;
        if ($scoredIndicators > 0 && $activeBobot > 0) {
            $finalAntara = round(($totalNilaiAntara / $activeBobot) * 100.0, 2);
            $finalBatas = round(($totalNilaiBatasBawah / $activeBobot) * 100.0, 2);
        }

        return [
            'template_key' => $template['key'],
            'template_label' => $template['label'],
            'target_pa' => (float) $template['target_pa'],
            'sections' => $sections,
            'totals' => [
                'bobot' => round($totalBobot, 2),
                'active_bobot' => round($activeBobot, 2),
                'nilai_antara' => $finalAntara,
                'nilai_batas_bawah' => $finalBatas,
                'filled_indicators' => $filledIndicators,
                'total_indicators' => $totalIndicators,
            ],
        ];
    }
}
