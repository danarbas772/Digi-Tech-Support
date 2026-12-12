<?php

namespace Database\Seeders;

use App\Models\CutiKuota;
use App\Models\User;
use Illuminate\Database\Seeder;
use PhpOffice\PhpSpreadsheet\IOFactory;

class CutiSeeder extends Seeder
{
    public function run(): void
    {
        $filePath = 'c:/Users/yudak/Downloads/digidc/INSPECTION 2026 - REKAP KEHADIRAN & KETEPATAN HADIR CC ICONNET SMG.xlsx';
        if (!file_exists($filePath)) {
            $this->command?->warn("File inspection tidak ditemukan di {$filePath}");
            return;
        }

        ini_set('memory_limit', '1024M');

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(false);
        $reader->setLoadSheetsOnly(['TOTAL CUTI', 'REKAP ALL NAKER s.d BULAN BERJA']);
        $spreadsheet = $reader->load($filePath);

        // Build User lookup map by normalized name
        $userMap = [];
        foreach (User::all() as $u) {
            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            $userMap[$norm] = $u;
        }

        // Build Metrics lookup from REKAP ALL NAKER s.d BULAN BERJA
        $metricsMap = [];
        $rekapSheet = $spreadsheet->getSheetByName('REKAP ALL NAKER s.d BULAN BERJA');
        if ($rekapSheet) {
            $hRowRekap = $rekapSheet->getHighestDataRow();
            for ($r = 2; $r <= $hRowRekap; $r++) {
                $n = trim((string)$rekapSheet->getCell('B' . $r)->getValue());
                if (empty($n) || strtoupper($n) === 'NAMA') continue;
                $normN = strtolower(preg_replace('/\s+/', ' ', $n));

                $khd = (float)$rekapSheet->getCell('G' . $r)->getOldCalculatedValue();
                $ktptn = (float)$rekapSheet->getCell('I' . $r)->getOldCalculatedValue();
                $late = (int)$rekapSheet->getCell('M' . $r)->getOldCalculatedValue();
                $ctd = (int)$rekapSheet->getCell('J' . $r)->getOldCalculatedValue();

                $metricsMap[$normN] = [
                    'kehadiran_pct'       => $khd > 0 ? round($khd * 100, 2) : 100.00,
                    'ketepatan_hadir_pct' => $ktptn > 0 ? round($ktptn * 100, 2) : 100.00,
                    'total_late_minutes'  => $late,
                    'total_ctd'           => $ctd,
                ];
            }
        }

        // Process TOTAL CUTI sheet
        $cutiSheet = $spreadsheet->getSheetByName('TOTAL CUTI');
        if (!$cutiSheet) return;

        $hRow = $cutiSheet->getHighestDataRow();
        $importedCount = 0;

        $monthCols = [
            'F' => 'JAN', 'G' => 'FEB', 'H' => 'MAR', 'I' => 'APR',
            'J' => 'MEI', 'K' => 'JUN', 'L' => 'JUL', 'M' => 'AGU',
            'N' => 'SEP', 'O' => 'OKT', 'P' => 'NOV', 'Q' => 'DES'
        ];

        for ($r = 2; $r <= $hRow; $r++) {
            $nama = trim((string)$cutiSheet->getCell('B' . $r)->getValue());
            if (empty($nama) || $nama === '0' || strtoupper($nama) === 'NAMA') continue;

            $normNama = strtolower(preg_replace('/\s+/', ' ', $nama));
            $matchedUser = $userMap[$normNama] ?? null;

            $jk = trim((string)($cutiSheet->getCell('D' . $r)->getOldCalculatedValue() ?: $cutiSheet->getCell('D' . $r)->getValue()));
            if (empty($jk)) $jk = $matchedUser?->gender ?? 'PRIA';

            $lay = trim((string)($cutiSheet->getCell('E' . $r)->getOldCalculatedValue() ?: $cutiSheet->getCell('E' . $r)->getValue()));
            if (empty($lay) || str_starts_with($lay, '=')) {
                $lay = $matchedUser?->jabatan ?? (stripos($nama, 'SIGIT') !== false ? 'NON CSO - SUPPORT' : 'CSO INBOUND');
            }

            // Seluruh naker tanpa terkecuali berhak mendapat 12 hari cuti tahunan per tahun
            $hak = 12;

            // Data pemakaian cuti awal & CTD dikosongkan (0) agar statistik mulai bersih tanpa data dummy Excel
            $diambil = 0;
            $sisa = $hak;
            $ket = 'SISA CUTI AMAN';

            $monthlyUsage = array_fill_keys(array_values($monthCols), 0);

            $metrics = $metricsMap[$normNama] ?? [
                'kehadiran_pct'       => 100.00,
                'ketepatan_hadir_pct' => 100.00,
                'total_late_minutes'  => 0,
                'total_ctd'           => 0,
            ];
            $metrics['total_ctd'] = 0;

            CutiKuota::updateOrCreate(
                [
                    'nama'  => $nama,
                    'tahun' => 2026,
                ],
                [
                    'user_id'             => $matchedUser?->id,
                    'site'                => 'SMG',
                    'gender'              => $jk,
                    'layanan'             => $lay,
                    'hak_cuti'            => $hak,
                    'cuti_diambil'        => $diambil,
                    'sisa_cuti'           => $sisa,
                    'status_cuti'         => $ket,
                    'keterangan'          => $ket,
                    'kehadiran_pct'       => $metrics['kehadiran_pct'],
                    'ketepatan_hadir_pct' => $metrics['ketepatan_hadir_pct'],
                    'total_late_minutes'  => $metrics['total_late_minutes'],
                    'total_ctd'           => $metrics['total_ctd'],
                    'monthly_usage'       => $monthlyUsage,
                ]
            );

            $importedCount++;
        }

        $this->command?->info("Berhasil mengimpor {$importedCount} data kuota cuti tahunan 2026.");

        // Pastikan seluruh user naker terdaftar (Agent, TS, DC, SPV, atau memiliki jabatan/layanan) juga memiliki kuota 12 hari/tahun
        $existingKuotas = CutiKuota::where('tahun', 2026)->get();
        $kuotaByNormName = [];
        foreach ($existingKuotas as $k) {
            $kuotaByNormName[strtolower(preg_replace('/\s+/', ' ', trim($k->nama)))] = $k;
        }

        foreach (User::with('roles')->get() as $u) {
            $isNaker = $u->hasAnyRole(['DC', 'TS', 'Agent', 'SPV']) || !empty(trim((string)$u->jabatan));
            if (!$isNaker) continue;

            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            if (isset($kuotaByNormName[$norm])) continue;

            CutiKuota::create([
                'user_id'             => $u->id,
                'nama'                => trim($u->name),
                'site'                => 'SMG',
                'gender'              => $u->gender ?: null,
                'layanan'             => $u->jabatan ?: ($u->hasRole('DC') ? 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL' : ($u->hasRole('TS') ? 'NON CSO - TECHNICAL SUPPORT' : 'CSO INBOUND')),
                'tahun'               => 2026,
                'hak_cuti'            => 12,
                'cuti_diambil'        => 0,
                'sisa_cuti'           => 12,
                'status_cuti'         => 'SISA CUTI AMAN',
                'keterangan'          => 'SISA CUTI AMAN',
                'kehadiran_pct'       => 100.00,
                'ketepatan_hadir_pct' => 100.00,
                'total_late_minutes'  => 0,
                'total_ctd'           => 0,
            ]);
        }

        // Permohonan dummy dinonaktifkan agar data bersih untuk konfigurasi & pengujian mandiri oleh Desk Control.
        // Jika dibutuhkan untuk demo data sampel, dapat diaktifkan kembali.
    }

    private function createSeededRequest(string $nama, ?int $userId, string $layanan, string $reqType, array $dates, ?int $dcUserId): void
    {
        if (empty($dates)) return;
        $startDate = $dates[0];
        $endDate = end($dates);
        $totalDays = count($dates);

        // Balance pending and approved so user sees both views working
        $isPending = in_array($startDate, ['2026-11-04', '2026-11-08', '2026-11-03', '2026-11-14', '2026-11-19', '2026-11-23', '2026-11-12', '2026-11-17', '2026-11-05']);
        $isSwitch = in_array($startDate, ['2026-11-07']);

        $status = $isPending ? 'PENDING' : ($isSwitch ? 'APPROVED_SWITCH' : 'APPROVED_SESUAI');
        $switchNotes = $isSwitch ? 'Jadwal digeser oleh Desk Control untuk memenuhi kuota shift operasional.' : ($isPending ? null : 'Disetujui sesuai permohonan naker.');

        \App\Models\CutiRequest::updateOrCreate(
            [
                'nama'         => $nama,
                'request_type' => $reqType,
                'start_date'   => $startDate,
            ],
            [
                'user_id'             => $userId,
                'layanan'             => $layanan,
                'end_date'            => $endDate,
                'dates_requested'     => $dates,
                'dates_approved'      => $isPending ? null : $dates,
                'total_days'          => $totalDays,
                'alasan'              => ($reqType === 'REQ_OFF') ? 'Keperluan keluarga / request hari libur (OFF).' : 'Pengambilan hak cuti tahunan.',
                'kehadiran_pct'       => 100.00,
                'ketepatan_hadir_pct' => 100.00,
                'late_minutes'        => 0,
                'status'              => $status,
                'switch_notes'        => $switchNotes,
                'approved_by'         => $isPending ? null : $dcUserId,
                'approved_at'         => $isPending ? null : now()->subDays(2),
            ]
        );
    }
}
