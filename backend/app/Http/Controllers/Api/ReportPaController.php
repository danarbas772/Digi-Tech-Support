<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiKuota;
use App\Models\CutiLabulEntry;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportPaController extends Controller
{
    /**
     * Profile PA untuk akun yang sedang login (semua role).
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        return response()->json($this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods));
    }

    /**
     * Profile PA untuk akun user lain (khusus Admin, SPV, DC, Management).
     */
    public function show(Request $request, User $user): JsonResponse
    {
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        return response()->json($this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods));
    }

    /**
     * Daftar seluruh naker untuk pencarian & monitoring Report All PA
     * (khusus Admin, SPV, DC, Management).
     */
    public function all(Request $request): JsonResponse
    {
        [$tahun, $bulan, $availablePeriods] = $this->resolvePeriod($request);

        $search = trim((string) $request->query('search', ''));
        $teamLeader = trim((string) $request->query('team_leader', ''));
        $layanan = trim((string) $request->query('layanan', ''));

        $kuotaMap = CutiKuota::query()
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('user_id');

        $labulEntries = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get();

        $labulByUserId = $labulEntries->whereNotNull('user_id')->keyBy('user_id');
        $labulByNormName = $labulEntries->keyBy(fn ($e) => $this->normalizeName($e->norm_nama ?: $e->nama));

        $users = User::query()
            ->with('roles')
            ->orderBy('name')
            ->get();

        $rows = [];
        $teamLeaderSet = [];
        $layananSet = [];
        $matchedLabulIds = [];

        foreach ($users as $user) {
            $kuota = $kuotaMap->get($user->id);

            // Jika naker sudah resign pada bulan sebelumnya, tiadakan dari Report All PA bulan berikutnya
            if (
                $user->isResignedForPeriod($tahun, $bulan)
                || ($kuota && $kuota->isResignedForPeriod($tahun, $bulan))
            ) {
                continue;
            }

            $normName = $this->normalizeName($user->name);
            $labul = $labulByUserId->get($user->id) ?? $labulByNormName->get($normName);

            $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
            $userLayanan = trim((string) ($labul?->layanan ?: ($kuota?->layanan ?? '')));
            $userSite = trim((string) ($labul?->site ?: ($kuota?->site ?? 'SMG')));
            $userEmailLower = strtolower(trim((string) $user->email));
            $userJabatan = trim((string) ($user->jabatan ?? ''));

            // Kecualikan akun dummy / support / sistem (tanpa layanan atau email placeholder)
            if (
                str_ends_with($userEmailLower, '@example.com')
                || $userEmailLower === 'agent@ts.internal'
                || ($userLayanan === '' && $userJabatan === '' && !$labul)
            ) {
                continue;
            }

            if ($labul) {
                $matchedLabulIds[$labul->id] = true;
            }

            if ($userTl !== '') {
                $teamLeaderSet[$userTl] = true;
            }
            if ($userLayanan !== '') {
                $layananSet[$userLayanan] = true;
            }

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $haystack = mb_strtolower(implode(' ', [
                    $user->name,
                    $user->email,
                    $user->finger_id ?? '',
                    $userTl,
                    $userLayanan,
                    $user->jabatan ?? '',
                ]));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }

            if ($teamLeader !== '' && strcasecmp($userTl, $teamLeader) !== 0) {
                continue;
            }

            if ($layanan !== '' && strcasecmp($userLayanan, $layanan) !== 0) {
                continue;
            }

            $resignedYear = $user->resigned_year ?: $kuota?->resigned_year;
            $resignedMonth = $user->resigned_month ?: $kuota?->resigned_month;
            $isResignedThisMonth = $resignedYear === $tahun && $resignedMonth === $bulan;

            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'jabatan' => $user->jabatan,
                'finger_id' => $user->finger_id ?: $kuota?->finger_id,
                'team_leader' => $userTl !== '' ? $userTl : null,
                'layanan' => $userLayanan !== '' ? $userLayanan : null,
                'site' => $userSite !== '' ? $userSite : null,
                'has_labul' => $labul !== null,
                'is_resigned' => false,
                'is_resigned_this_month' => $isResignedThisMonth,
                'is_deleted_user' => false,
                'resign_effective_label' => $isResignedThisMonth ? $user->resign_effective_label : null,
                'kedisiplinan' => $labul ? [
                    'kehadiran_pct' => (float) $labul->kehadiran_pct,
                    'kehadiran_dengan_cuti_pct' => (float) $labul->kehadiran_dengan_cuti_pct,
                    'ketepatan_hadir_pct' => (float) $labul->ketepatan_hadir_pct,
                    'jumlah_telat' => (int) $labul->jumlah_telat,
                    'total_late_minutes' => (int) $labul->total_late_minutes,
                    'sk_days' => (int) $labul->sk_days,
                    'iz_days' => (int) $labul->iz_days,
                    'ik_days' => (int) $labul->ik_days,
                    'al_days' => (int) $labul->al_days,
                    'cuti_days' => (int) $labul->cuti_days,
                    'ctsk_days' => (int) $labul->ctsk_days,
                    'ctd_days' => (int) $labul->ctd_days,
                ] : null,
                'produktivitas_status' => 'pending',
                'kinerja_layanan_status' => 'pending',
            ];
        }

        // Tetap tampilkan naker yang sudah dihapus dari tabel users namun masih memiliki data Labul pada bulan tersebut
        foreach ($labulEntries as $entry) {
            if (isset($matchedLabulIds[$entry->id])) {
                continue;
            }
            // Jika user masih ada tapi sudah difilter karena resign di bulan sebelumnya, jangan munculkan ulang
            if ($entry->user_id && $users->contains('id', $entry->user_id)) {
                continue;
            }

            $entryLayanan = trim((string) ($entry->layanan ?? ''));
            $entrySite = trim((string) ($entry->site ?? 'SMG'));
            if ($entryLayanan !== '') {
                $layananSet[$entryLayanan] = true;
            }

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $haystack = mb_strtolower(implode(' ', [
                    $entry->nama,
                    $entry->username_sip ?? '',
                    $entryLayanan,
                    $entry->level ?? '',
                ]));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }

            if ($teamLeader !== '') {
                continue;
            }

            if ($layanan !== '' && strcasecmp($entryLayanan, $layanan) !== 0) {
                continue;
            }

            $rows[] = [
                'id' => null,
                'labul_entry_id' => $entry->id,
                'name' => $entry->nama,
                'email' => $entry->username_sip ? "{$entry->username_sip}@ts.internal" : '-',
                'roles' => ['Arsip Labul'],
                'jabatan' => $entry->level,
                'finger_id' => null,
                'team_leader' => null,
                'layanan' => $entryLayanan !== '' ? $entryLayanan : null,
                'site' => $entrySite !== '' ? $entrySite : null,
                'has_labul' => true,
                'is_resigned' => false,
                'is_resigned_this_month' => false,
                'is_deleted_user' => true,
                'resign_effective_label' => null,
                'kedisiplinan' => [
                    'kehadiran_pct' => (float) $entry->kehadiran_pct,
                    'kehadiran_dengan_cuti_pct' => (float) $entry->kehadiran_dengan_cuti_pct,
                    'ketepatan_hadir_pct' => (float) $entry->ketepatan_hadir_pct,
                    'jumlah_telat' => (int) $entry->jumlah_telat,
                    'total_late_minutes' => (int) $entry->total_late_minutes,
                    'sk_days' => (int) $entry->sk_days,
                    'iz_days' => (int) $entry->iz_days,
                    'ik_days' => (int) $entry->ik_days,
                    'al_days' => (int) $entry->al_days,
                    'cuti_days' => (int) $entry->cuti_days,
                    'ctsk_days' => (int) $entry->ctsk_days,
                    'ctd_days' => (int) $entry->ctd_days,
                ],
                'produktivitas_status' => 'pending',
                'kinerja_layanan_status' => 'pending',
            ];
        }

        $withLabul = array_values(array_filter($rows, fn ($r) => $r['has_labul']));
        $avgKehadiran = count($withLabul) > 0
            ? round(array_sum(array_map(fn ($r) => $r['kedisiplinan']['kehadiran_pct'], $withLabul)) / count($withLabul), 2)
            : null;
        $avgKetepatan = count($withLabul) > 0
            ? round(array_sum(array_map(fn ($r) => $r['kedisiplinan']['ketepatan_hadir_pct'], $withLabul)) / count($withLabul), 2)
            : null;

        $teamLeaders = array_keys($teamLeaderSet);
        sort($teamLeaders, SORT_NATURAL | SORT_FLAG_CASE);

        $layanans = array_keys($layananSet);
        sort($layanans, SORT_NATURAL | SORT_FLAG_CASE);

        return response()->json([
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'available_periods' => $availablePeriods,
            'filters' => [
                'team_leaders' => $teamLeaders,
                'layanans' => $layanans,
            ],
            'summary' => [
                'total_naker' => count($rows),
                'with_labul' => count($withLabul),
                'avg_kehadiran_pct' => $avgKehadiran,
                'avg_ketepatan_hadir_pct' => $avgKetepatan,
            ],
            'data' => $rows,
        ]);
    }

    private function resolvePeriod(Request $request): array
    {
        $availablePeriods = CutiLabulEntry::query()
            ->select('tahun', 'bulan')
            ->distinct()
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->get()
            ->map(fn ($row) => [
                'tahun' => (int) $row->tahun,
                'bulan' => (int) $row->bulan,
            ])
            ->values()
            ->all();

        $reqTahun = $request->query('tahun');
        $reqBulan = $request->query('bulan');

        if ($reqTahun && $reqBulan) {
            return [(int) $reqTahun, (int) $reqBulan, $availablePeriods];
        }

        if (count($availablePeriods) > 0) {
            return [$availablePeriods[0]['tahun'], $availablePeriods[0]['bulan'], $availablePeriods];
        }

        return [(int) now()->year, (int) now()->month, $availablePeriods];
    }

    private function buildProfilePayload(User $user, int $tahun, int $bulan, array $availablePeriods): array
    {
        $user->loadMissing('roles');

        $kuota = CutiKuota::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->first();

        $normName = $this->normalizeName($user->name);
        $labul = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where(function ($q) use ($user, $normName) {
                $q->where('user_id', $user->id);
                if ($normName !== '') {
                    $q->orWhere('norm_nama', $normName);
                }
            })
            ->first();

        $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
        $userLayanan = trim((string) ($labul?->layanan ?: ($kuota?->layanan ?? '')));
        $userSite = trim((string) ($labul?->site ?: ($kuota?->site ?? 'SMG')));

        $kehadiranPct = $labul ? (float) $labul->kehadiran_pct : null;
        $ketepatanPct = $labul ? (float) $labul->ketepatan_hadir_pct : null;

        // Bangun tabel evaluasi PA sesuai format standar (3 kategori, 11 indikator)
        $paSections = [
            [
                'key' => 'kedisiplinan',
                'title' => 'I. Kedisiplinan',
                'items' => [
                    $this->buildIndicator(1, 'Adherence To Schedule - Kehadiran', 'persen', 'Positif', 100, 15.00, $kehadiranPct, $labul ? 'Labul' : null),
                    $this->buildIndicator(2, 'Attendance to Schedule - Ketepatan Hadir', 'persen', 'Positif', 100, 5.00, $ketepatanPct, $labul ? 'Labul' : null),
                    $this->buildIndicator(3, 'Kepatuhan', 'Nilai', 'Negatif', 0, 5.00, null, null),
                    $this->buildIndicator(4, 'Auxiliary', 'Persen', 'Negatif', 100, 5.00, null, null),
                    $this->buildIndicator(5, 'Pelaksanaan Kegiatan Pembinaan', 'Kegiatan', 'Positif', 1, 2.50, null, null),
                    $this->buildIndicator(6, 'Interactive Briefing (IB)', 'Persen', 'Positif', 100, 2.50, null, null),
                ],
            ],
            [
                'key' => 'produktivitas',
                'title' => 'II. Produktivitas',
                'items' => [
                    $this->buildIndicator(7, 'Total Handling Digital Live Chat', 'Posting', 'Positif', 703, 25.00, null, null),
                    $this->buildIndicator(8, 'Agent Respon Time Chat', 'detik', 'Negatif', 30, 10.00, null, null),
                ],
            ],
            [
                'key' => 'kinerja_layanan',
                'title' => 'III. Kinerja Layanan',
                'items' => [
                    $this->buildIndicator(9, 'CA (%) Individu', 'persen', 'Positif', 85, 12.50, null, null),
                    $this->buildIndicator(10, 'FCR (%) Individu', 'persen', 'Positif', 85, 10.00, null, null),
                    $this->buildIndicator(11, 'Pencapaian Kuis', 'nilai', 'Positif', 80, 7.50, null, null),
                ],
            ],
        ];

        $totalBobot = 0.0;
        $totalNilaiAntara = 0.0;
        $totalNilaiBatasBawah = 0.0;
        $filledIndicators = 0;

        foreach ($paSections as &$section) {
            $sectionBobot = 0.0;
            $sectionAntara = 0.0;
            $sectionBatas = 0.0;
            $sectionFilled = 0;

            foreach ($section['items'] as $item) {
                $sectionBobot += (float) $item['bobot'];
                $totalBobot += (float) $item['bobot'];
                if ($item['nilai_antara'] !== null) {
                    $sectionAntara += (float) $item['nilai_antara'];
                    $totalNilaiAntara += (float) $item['nilai_antara'];
                }
                if ($item['nilai_batas_bawah'] !== null) {
                    $sectionBatas += (float) $item['nilai_batas_bawah'];
                    $totalNilaiBatasBawah += (float) $item['nilai_batas_bawah'];
                }
                if ($item['realisasi'] !== null) {
                    $sectionFilled++;
                    $filledIndicators++;
                }
            }

            $section['subtotal_bobot'] = round($sectionBobot, 2);
            $section['subtotal_nilai_antara'] = $sectionFilled > 0 ? round($sectionAntara, 2) : null;
            $section['subtotal_nilai_batas_bawah'] = $sectionFilled > 0 ? round($sectionBatas, 2) : null;
            $section['filled_count'] = $sectionFilled;
            $section['total_count'] = count($section['items']);
        }
        unset($section);

        $kedisiplinan = [
            'has_data' => $labul !== null,
            'source' => $labul ? 'Labul' : null,
            'kehadiran_pct' => $kehadiranPct,
            'kehadiran_dengan_cuti_pct' => $labul ? (float) $labul->kehadiran_dengan_cuti_pct : null,
            'ketepatan_hadir_pct' => $ketepatanPct,
            'total_hari_kerja' => $labul ? (int) $labul->total_hari_kerja : 0,
            'total_masuk_tanpa_cuti' => $labul ? (int) $labul->total_masuk_tanpa_cuti : 0,
            'total_tidak_masuk_tanpa_cuti' => $labul ? (int) $labul->total_tidak_masuk_tanpa_cuti : 0,
            'total_masuk_dengan_cuti' => $labul ? (int) $labul->total_masuk_dengan_cuti : 0,
            'total_tidak_masuk_dengan_cuti' => $labul ? (int) $labul->total_tidak_masuk_dengan_cuti : 0,
            'jumlah_telat' => $labul ? (int) $labul->jumlah_telat : 0,
            'total_late_minutes' => $labul ? (int) $labul->total_late_minutes : 0,
            'sk_days' => $labul ? (int) $labul->sk_days : 0,
            'iz_days' => $labul ? (int) $labul->iz_days : 0,
            'ik_days' => $labul ? (int) $labul->ik_days : 0,
            'al_days' => $labul ? (int) $labul->al_days : 0,
            'cuti_days' => $labul ? (int) $labul->cuti_days : 0,
            'ctsk_days' => $labul ? (int) $labul->ctsk_days : 0,
            'ctd_days' => $labul ? (int) $labul->ctd_days : 0,
            'tr_days' => $labul ? (int) $labul->tr_days : 0,
            'catatan' => $labul?->catatan,
            'ket_telat' => $labul?->ket_telat,
            'ket_sakit_ctd' => $labul?->ket_sakit_ctd,
            'cuti_tahunan' => $kuota ? [
                'hak_cuti' => (int) $kuota->hak_cuti,
                'cuti_diambil' => (int) $kuota->cuti_diambil,
                'sisa_cuti' => (int) $kuota->sisa_cuti,
                'total_ctd' => (int) $kuota->total_ctd,
                'status_cuti' => $kuota->status_cuti,
            ] : null,
        ];

        $produktivitas = [
            'has_data' => false,
            'source' => null,
            'metrics' => [
                ['label' => 'Total Handling Digital Live Chat', 'value' => null, 'unit' => ''],
                ['label' => 'Agent Respon Time Chat', 'value' => null, 'unit' => ' detik'],
            ],
            'note' => 'Data belum tersedia di database. Akan terisi setelah Upload Data Tarikan dihubungkan.',
        ];

        $kinerjaLayanan = [
            'has_data' => false,
            'source' => null,
            'metrics' => [
                ['label' => 'CA (%) Individu', 'value' => null, 'unit' => '%'],
                ['label' => 'FCR (%) Individu', 'value' => null, 'unit' => '%'],
                ['label' => 'Pencapaian Kuis', 'value' => null, 'unit' => ''],
            ],
            'note' => 'Data belum tersedia di database. Akan terisi setelah Upload Data Tarikan dihubungkan.',
        ];

        $docMonth = str_pad((string) $bulan, 2, '0', STR_PAD_LEFT);
        $docYear = substr((string) $tahun, -2);
        $docNumber = "ICONNET/F.PA/{$docMonth}-{$docYear}/00";

        return [
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'doc_number' => $docNumber,
            'available_periods' => $availablePeriods,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'jabatan' => $user->jabatan,
                'nik' => $user->finger_id ?: $kuota?->finger_id,
                'finger_id' => $user->finger_id ?: $kuota?->finger_id,
                'team_leader' => $userTl !== '' ? $userTl : null,
                'layanan' => $userLayanan !== '' ? $userLayanan : null,
                'site' => $userSite !== '' ? $userSite : null,
                'join_date' => $user->join_date?->format('Y-m-d') ?: $kuota?->join_date?->format('Y-m-d'),
                'is_resigned' => $user->isResignedForPeriod($tahun, $bulan),
            ],
            'categories' => [
                'kedisiplinan' => $kedisiplinan,
                'produktivitas' => $produktivitas,
                'kinerja_layanan' => $kinerjaLayanan,
            ],
            'pa_table' => [
                'sections' => $paSections,
                'totals' => [
                    'bobot' => round($totalBobot, 2),
                    'nilai_antara' => $filledIndicators > 0 ? round($totalNilaiAntara, 2) : null,
                    'nilai_batas_bawah' => $filledIndicators > 0 ? round($totalNilaiBatasBawah, 2) : null,
                    'filled_indicators' => $filledIndicators,
                    'total_indicators' => 11,
                ],
            ],
        ];
    }

    private function buildIndicator(
        int $no,
        string $indikator,
        string $satuan,
        string $polaritas,
        float $target,
        float $bobot,
        ?float $realisasi,
        ?string $source
    ): array {
        $nilaiAntara = null;
        $nilaiBatasBawah = null;
        $feedback = null;

        if ($realisasi !== null) {
            if ($polaritas === 'Positif') {
                $nilaiAntara = $target > 0 ? ($realisasi / $target) * $bobot : $bobot;
                $nilaiBatasBawah = min($nilaiAntara, $bobot);
                $feedback = $realisasi >= $target ? 'Sudah tercapai' : 'Belum tercapai';
            } else {
                // Polaritas Negatif
                if ($target <= 0) {
                    $nilaiAntara = $realisasi <= 0 ? $bobot : max(0, $bobot - $realisasi);
                } else {
                    $nilaiAntara = (2 - ($realisasi / $target)) * $bobot;
                }
                $nilaiBatasBawah = min(max($nilaiAntara, 0), $bobot);
                $feedback = $realisasi <= $target ? 'Sudah tercapai' : 'Belum tercapai';
            }

            $nilaiAntara = round($nilaiAntara, 2);
            $nilaiBatasBawah = round($nilaiBatasBawah, 2);
        }

        return [
            'no' => $no,
            'indikator' => $indikator,
            'satuan' => $satuan,
            'polaritas' => $polaritas,
            'target' => $target,
            'bobot' => $bobot,
            'realisasi' => $realisasi,
            'nilai_antara' => $nilaiAntara,
            'nilai_batas_bawah' => $nilaiBatasBawah,
            'feedback' => $feedback,
            'source' => $source,
        ];
    }

    private function normalizeName(?string $value): string
    {
        $clean = strtolower(trim((string) $value));
        $clean = preg_replace('/\s+/', ' ', $clean);
        return (string) $clean;
    }
}
