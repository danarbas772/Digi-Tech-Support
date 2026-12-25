<?php

namespace App\Services;

class PaFormulaService
{
    public const TARGET_PA_TOTAL = 85.00;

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
            'na_equals_bobot' => true,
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
                            'satuan' => 'Persen',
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
     * Hitung satu baris indikator PA memakai rumus standar:
     * - Jika realisasi = 'N/A' dan indikator memiliki na_equals_bobot=true:
     *   nilai_antara = bobot, nilai_batas_bawah = bobot, feedback = 'Sudah tercapai'
     * - Polaritas Positif:
     *   nilai_antara = (realisasi / target) * bobot
     *   nilai_batas_bawah = min(nilai_antara, bobot)
     * - Polaritas Negatif:
     *   target <= 0: realisasi <= 0 ? bobot : max(0, bobot - realisasi)
     *   target > 0: (2 - (realisasi / target)) * bobot
     *   nilai_batas_bawah = min(max(nilai_antara, 0), bobot)
     */
    public function calculateIndicator(array $def, mixed $realisasi, ?string $source = null): array
    {
        $bobot = (float) $def['bobot'];
        $target = (float) $def['target'];
        $polaritas = (string) $def['polaritas'];
        $naEqualsBobot = (bool) ($def['na_equals_bobot'] ?? false);

        $nilaiAntara = null;
        $nilaiBatasBawah = null;
        $feedback = null;
        $isNa = false;
        $normalizedRealisasi = null;

        if (is_string($realisasi) && in_array(strtoupper(trim($realisasi)), ['N/A', 'NA'], true)) {
            $isNa = true;
            $normalizedRealisasi = 'N/A';
            if ($naEqualsBobot) {
                $nilaiAntara = round($bobot, 2);
                $nilaiBatasBawah = round($bobot, 2);
                $feedback = 'Sudah tercapai';
            }
        } elseif ($realisasi !== null && $realisasi !== '' && is_numeric($realisasi)) {
            $num = (float) $realisasi;
            $normalizedRealisasi = $num;

            if ($polaritas === 'Positif') {
                $rawAntara = $target > 0 ? ($num / $target) * $bobot : $bobot;
                $rawBatas = min($rawAntara, $bobot);
                $feedback = $num >= $target ? 'Sudah tercapai' : 'Belum tercapai';
            } else {
                if ($target <= 0) {
                    $rawAntara = $num <= 0 ? $bobot : max(0.0, $bobot - $num);
                } else {
                    $rawAntara = (2.0 - ($num / $target)) * $bobot;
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
            'target' => $target,
            'bobot' => $bobot,
            'realisasi' => $normalizedRealisasi,
            'is_na' => $isNa,
            'nilai_antara' => $nilaiAntara,
            'nilai_batas_bawah' => $nilaiBatasBawah,
            'feedback' => $feedback,
            'source' => $source,
        ];
    }

    /**
     * Bangun struktur lengkap `pa_table` berdasarkan template layanan dan map nilai realisasi per `code`.
     */
    public function buildPaTable(string $templateKey, array $valuesByCode = [], array $sourcesByCode = []): array
    {
        $template = self::TEMPLATES[$templateKey] ?? self::TEMPLATES['digilive'];

        $sections = [];
        $totalBobot = 0.0;
        $totalNilaiAntara = 0.0;
        $totalNilaiBatasBawah = 0.0;
        $filledIndicators = 0;
        $totalIndicators = 0;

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

                $calc = $this->calculateIndicator($itemDef, $rawValue, $source);
                $calculatedItems[] = $calc;

                $totalIndicators++;
                $sectionBobot += (float) $calc['bobot'];
                $totalBobot += (float) $calc['bobot'];

                if ($calc['nilai_antara'] !== null) {
                    $sectionAntara += (float) $calc['nilai_antara'];
                    $totalNilaiAntara += (float) $calc['nilai_antara'];
                }
                if ($calc['nilai_batas_bawah'] !== null) {
                    $sectionBatas += (float) $calc['nilai_batas_bawah'];
                    $totalNilaiBatasBawah += (float) $calc['nilai_batas_bawah'];
                }
                if ($calc['realisasi'] !== null) {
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

        return [
            'template_key' => $template['key'],
            'template_label' => $template['label'],
            'target_pa' => (float) $template['target_pa'],
            'sections' => $sections,
            'totals' => [
                'bobot' => round($totalBobot, 2),
                'nilai_antara' => $filledIndicators > 0 ? round($totalNilaiAntara, 2) : null,
                'nilai_batas_bawah' => $filledIndicators > 0 ? round($totalNilaiBatasBawah, 2) : null,
                'filled_indicators' => $filledIndicators,
                'total_indicators' => $totalIndicators,
            ],
        ];
    }
}
