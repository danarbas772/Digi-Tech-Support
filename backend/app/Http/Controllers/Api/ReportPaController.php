<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiKuota;
use App\Models\CutiLabulEntry;
use App\Models\ReportPaValue;
use App\Models\User;
use App\Services\PaFormulaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportPaController extends Controller
{
    public function __construct(private PaFormulaService $formulaService)
    {
    }

    /**
     * Daftar rumus & template PA per layanan (untuk referensi & data import).
     */
    public function templates(): JsonResponse
    {
        return response()->json([
            'target_pa' => PaFormulaService::TARGET_PA_TOTAL,
            'templates' => $this->formulaService->getTemplateCatalog(),
        ]);
    }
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
     * Simpan perubahan manual nilai kolom Realisasi per indikator (khusus Admin, SPV, DC, Management).
     * Indikator 'kehadiran' dan 'ketepatan_hadir' tidak dapat diubah karena bersumber dari Labul.
     */
    public function updateValues(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
            'values' => ['required', 'array'],
        ]);

        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $incomingValues = $validated['values'];
        $actorId = $request->user()?->id;

        // Tentukan indikator valid sesuai template layanan user
        $kuota = CutiKuota::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->first();
        $userLayanan = $this->resolveUserLayanan($user, $kuota, null);
        $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);
        $catalog = $this->formulaService->getTemplateCatalog();
        $template = $catalog[$templateKey] ?? $catalog['digilive'];

        $allowedDefs = [];
        foreach ($template['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $allowedDefs[$item['code']] = $item;
            }
        }

        $lockedCodes = ['kehadiran', 'ketepatan_hadir'];
        $savedCount = 0;

        foreach ($incomingValues as $code => $rawVal) {
            if (!isset($allowedDefs[$code]) || in_array($code, $lockedCodes, true)) {
                continue;
            }

            $def = $allowedDefs[$code];
            $allowNa = (bool) ($def['na_equals_bobot'] ?? false);

            $trimmed = is_string($rawVal) ? trim($rawVal) : $rawVal;
            if ($trimmed === null || $trimmed === '') {
                ReportPaValue::query()
                    ->where('user_id', $user->id)
                    ->where('tahun', $tahun)
                    ->where('bulan', $bulan)
                    ->where('indicator_code', $code)
                    ->delete();
                continue;
            }

            if (is_string($trimmed) && in_array(strtoupper($trimmed), ['N/A', 'NA'], true)) {
                return response()->json([
                    'message' => "Indikator \"{$def['indikator']}\" menggunakan angka (default 0 untuk Pembinaan).",
                ], 422);
            }

            // Normalisasi format angka Indonesia (koma -> titik, buang simbol %)
            $normalized = is_string($trimmed)
                ? str_replace(['%', ' '], '', str_replace(',', '.', $trimmed))
                : $trimmed;

            if (!is_numeric($normalized)) {
                return response()->json([
                    'message' => "Nilai untuk \"{$def['indikator']}\" harus berupa angka yang valid.",
                ], 422);
            }

            $numVal = (float) $normalized;
            if ($numVal < 0) {
                return response()->json([
                    'message' => "Nilai untuk \"{$def['indikator']}\" tidak boleh negatif.",
                ], 422);
            }

            ReportPaValue::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'tahun' => $tahun,
                    'bulan' => $bulan,
                    'indicator_code' => $code,
                ],
                [
                    'value_numeric' => $numVal,
                    'value_text' => null,
                    'updated_by' => $actorId,
                ]
            );
            $savedCount++;
        }

        [, , $availablePeriods] = $this->resolvePeriod($request);

        return response()->json([
            'message' => 'Realisasi PA berhasil disimpan.',
            'saved_count' => $savedCount,
            'profile' => $this->buildProfilePayload($user, $tahun, $bulan, $availablePeriods),
        ]);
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

        $labulByUserId = $labulEntries->whereNotNull('user_id')->groupBy('user_id');
        $labulByNormName = $labulEntries->groupBy(fn ($e) => $this->normalizeName($e->norm_nama ?: $e->nama));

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
            $userMasterLayanan = trim((string) ($user->jabatan ?: ($kuota?->layanan ?? '')));
            $candidateLabuls = $labulByUserId->get($user->id) ?? $labulByNormName->get($normName) ?? collect();
            $labul = $this->pickBestLabulEntry($candidateLabuls, $userMasterLayanan);

            $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
            $userLayanan = $this->resolveUserLayanan($user, $kuota, $labul);
            $userSite = trim((string) ($kuota?->site ?: ($labul?->site ?? 'SMG')));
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
                foreach ($candidateLabuls as $cEntry) {
                    $matchedLabulIds[$cEntry->id] = true;
                }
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
        $userMasterLayanan = trim((string) ($user->jabatan ?: ($kuota?->layanan ?? '')));
        $candidateLabuls = CutiLabulEntry::query()
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where(function ($q) use ($user, $normName) {
                $q->where('user_id', $user->id);
                if ($normName !== '') {
                    $q->orWhere('norm_nama', $normName);
                }
            })
            ->get();
        $labul = $this->pickBestLabulEntry($candidateLabuls, $userMasterLayanan);

        $userTl = trim((string) ($user->team_leader ?: ($kuota?->team_leader ?? '')));
        $userLayanan = $this->resolveUserLayanan($user, $kuota, $labul);
        $userSite = trim((string) ($kuota?->site ?: ($labul?->site ?? 'SMG')));

        $kehadiranPct = $labul ? (float) $labul->kehadiran_pct : null;
        $ketepatanPct = $labul ? (float) $labul->ketepatan_hadir_pct : null;

        // Tentukan template PA strictly dari layanan master data naker terbaru
        $templateKey = $this->formulaService->resolveTemplateKey($userLayanan);

        $valuesByCode = [];
        $sourcesByCode = [];

        if ($kehadiranPct !== null) {
            $valuesByCode['kehadiran'] = $kehadiranPct;
            $sourcesByCode['kehadiran'] = 'Labul';
        }
        if ($ketepatanPct !== null) {
            $valuesByCode['ketepatan_hadir'] = $ketepatanPct;
            $sourcesByCode['ketepatan_hadir'] = 'Labul';
        }

        // Timpa / isi indikator manual dari tabel report_pa_values
        // (kehadiran & ketepatan_hadir tetap terkunci dari Labul)
        $savedValues = ReportPaValue::query()
            ->where('user_id', $user->id)
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->get();

        foreach ($savedValues as $sv) {
            $code = (string) $sv->indicator_code;
            if (in_array($code, ['kehadiran', 'ketepatan_hadir'], true)) {
                continue;
            }
            if ($sv->value_text !== null && $sv->value_text !== '') {
                $valuesByCode[$code] = $sv->value_text;
                $sourcesByCode[$code] = 'Manual';
            } elseif ($sv->value_numeric !== null) {
                $valuesByCode[$code] = (float) $sv->value_numeric;
                $sourcesByCode[$code] = 'Manual';
            }
        }

        $paTable = $this->formulaService->buildPaTable($templateKey, $valuesByCode, $sourcesByCode);

        $prodSection = collect($paTable['sections'])->firstWhere('key', 'produktivitas');
        $kinerjaSection = collect($paTable['sections'])->firstWhere('key', 'kinerja_layanan');

        $formatUnit = function (array $item): string {
            $unit = strtolower((string) ($item['satuan'] ?? ''));
            if (!empty($item['display_as_pct']) || $unit === 'persen') return '%';
            if ($unit === 'detik') return ' detik';
            return '';
        };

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
            'has_data' => ($prodSection['filled_count'] ?? 0) > 0,
            'source' => null,
            'bobot' => $prodSection['subtotal_bobot'] ?? 35.00,
            'metrics' => collect($prodSection['items'] ?? [])->map(fn ($it) => [
                'label' => $it['indikator'],
                'value' => $it['realisasi'],
                'unit' => $formatUnit($it),
            ])->values()->all(),
            'note' => 'Data belum tersedia di database. Akan terisi setelah Upload Data Tarikan dihubungkan.',
        ];

        $kinerjaLayanan = [
            'has_data' => ($kinerjaSection['filled_count'] ?? 0) > 0,
            'source' => null,
            'bobot' => $kinerjaSection['subtotal_bobot'] ?? 30.00,
            'metrics' => collect($kinerjaSection['items'] ?? [])->map(fn ($it) => [
                'label' => $it['indikator'],
                'value' => $it['realisasi'],
                'unit' => $formatUnit($it),
            ])->values()->all(),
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
            'template_key' => $paTable['template_key'],
            'template_label' => $paTable['template_label'],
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
            'pa_table' => $paTable,
        ];
    }

    /**
     * Sinkronkan layanan PA selalu mengikuti master data naker terbaru:
     * users.jabatan -> cuti_kuotas.layanan -> cuti_labul_entries.layanan
     */
    private function resolveUserLayanan(User $user, ?CutiKuota $kuota, ?CutiLabulEntry $labul): string
    {
        $jabatan = trim((string) ($user->jabatan ?? ''));
        if ($jabatan !== '') {
            return $jabatan;
        }
        $kuotaLayanan = trim((string) ($kuota?->layanan ?? ''));
        if ($kuotaLayanan !== '') {
            return $kuotaLayanan;
        }
        return trim((string) ($labul?->layanan ?? ''));
    }

    /**
     * Jika 1 user punya lebih dari 1 baris Labul di periode yang sama,
     * prioritaskan baris yang template layanannya cocok dengan layanan aktif naker.
     */
    private function pickBestLabulEntry($entries, string $masterLayanan): ?CutiLabulEntry
    {
        if (!$entries || $entries->isEmpty()) {
            return null;
        }
        if ($entries->count() === 1) {
            return $entries->first();
        }
        if ($masterLayanan !== '') {
            $targetKey = $this->formulaService->resolveTemplateKey($masterLayanan);
            $matched = $entries->first(function (CutiLabulEntry $entry) use ($targetKey) {
                return $this->formulaService->resolveTemplateKey($entry->layanan) === $targetKey;
            });
            if ($matched) {
                return $matched;
            }
        }
        return $entries->sortByDesc('id')->first();
    }

    private function normalizeName(?string $value): string
    {
        $clean = strtolower(trim((string) $value));
        $clean = preg_replace('/\s+/', ' ', $clean);
        return (string) $clean;
    }
}
