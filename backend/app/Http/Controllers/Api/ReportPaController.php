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

        foreach ($users as $user) {
            $kuota = $kuotaMap->get($user->id);
            $normName = $this->normalizeName($user->name);
            $labul = $labulByUserId->get($user->id) ?? $labulByNormName->get($normName);

            $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
            $userLayanan = trim((string) ($labul?->layanan ?: ($kuota?->layanan ?? '')));
            $userSite = trim((string) ($labul?->site ?: ($kuota?->site ?? 'SMG')));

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
                'is_resigned' => $user->isResignedForPeriod($tahun, $bulan),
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

        $kedisiplinan = [
            'has_data' => $labul !== null,
            'source' => $labul ? 'Labul' : null,
            'kehadiran_pct' => $labul ? (float) $labul->kehadiran_pct : null,
            'kehadiran_dengan_cuti_pct' => $labul ? (float) $labul->kehadiran_dengan_cuti_pct : null,
            'ketepatan_hadir_pct' => $labul ? (float) $labul->ketepatan_hadir_pct : null,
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
                ['label' => 'Total Tiket / Interaksi', 'value' => null, 'unit' => ''],
                ['label' => 'Pencapaian Target', 'value' => null, 'unit' => '%'],
                ['label' => 'Rata-rata Output Harian', 'value' => null, 'unit' => '/hari'],
            ],
            'note' => 'Data produktivitas akan otomatis tampil setelah Upload Data Tarikan dihubungkan.',
        ];

        $kinerjaLayanan = [
            'has_data' => false,
            'source' => null,
            'metrics' => [
                ['label' => 'QA Score / Kualitas', 'value' => null, 'unit' => '%'],
                ['label' => 'CSAT / Kepuasan', 'value' => null, 'unit' => '%'],
                ['label' => 'SLA / Kepatuhan Layanan', 'value' => null, 'unit' => '%'],
            ],
            'note' => 'Data kinerja layanan akan otomatis tampil setelah Upload Data Tarikan dihubungkan.',
        ];

        return [
            'period' => [
                'tahun' => $tahun,
                'bulan' => $bulan,
            ],
            'available_periods' => $availablePeriods,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'jabatan' => $user->jabatan,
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
        ];
    }

    private function normalizeName(?string $value): string
    {
        $clean = strtolower(trim((string) $value));
        $clean = preg_replace('/\s+/', ' ', $clean);
        return (string) $clean;
    }
}
