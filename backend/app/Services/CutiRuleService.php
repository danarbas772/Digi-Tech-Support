<?php

namespace App\Services;

use App\Models\CutiKuota;
use App\Models\CutiLabulEntry;
use App\Models\CutiRequest;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class CutiRuleService
{
    public const DEFAULT_ANNUAL_QUOTA = 12;
    public const DEFAULT_MIN_TENURE_MONTHS = 12;
    public const DEFAULT_SUBMISSION_START_DAY = 5;
    public const DEFAULT_SUBMISSION_END_DAY = 10;
    public const SUBMISSION_MODES = ['SCHEDULED', 'OPEN', 'CLOSED'];
    public const DAILY_QUOTA_MODES = ['AUTO_RATIO', 'FIXED', 'UNLIMITED'];
    public const DEFAULT_DAILY_QUOTA_MODE = 'AUTO_RATIO';
    public const DEFAULT_DAILY_QUOTA_FIXED_MAX = 5;
    public const DEFAULT_DAILY_QUOTA_RATIO_DIVISOR = 10;

    private const SETTING_KEYS = [
        'cuti_annual_quota',
        'cuti_min_tenure_enabled',
        'cuti_min_tenure_months',
        'cuti_null_join_date_eligible',
        'cuti_allow_req_off_below_tenure',
        'cuti_submission_window_start_day',
        'cuti_submission_window_end_day',
        'cuti_submission_window_mode',
        'cuti_daily_quota_mode',
        'cuti_daily_quota_fixed_max',
        'cuti_daily_quota_ratio_divisor',
        'cuti_daily_quota_by_layanan',
    ];

    /**
     * Ambil konfigurasi kuota cuti & aturan kelayakan masa kerja aktif.
     */
    public function getRules(): array
    {
        $rows = Setting::whereIn('key', self::SETTING_KEYS)->pluck('value', 'key')->toArray();

        $annualQuota = isset($rows['cuti_annual_quota']) && is_numeric($rows['cuti_annual_quota'])
            ? max(0, min(60, (int)$rows['cuti_annual_quota']))
            : self::DEFAULT_ANNUAL_QUOTA;

        $minTenureMonths = isset($rows['cuti_min_tenure_months']) && is_numeric($rows['cuti_min_tenure_months'])
            ? max(0, min(120, (int)$rows['cuti_min_tenure_months']))
            : self::DEFAULT_MIN_TENURE_MONTHS;

        $windowStartDay = isset($rows['cuti_submission_window_start_day']) && is_numeric($rows['cuti_submission_window_start_day'])
            ? max(1, min(31, (int)$rows['cuti_submission_window_start_day']))
            : self::DEFAULT_SUBMISSION_START_DAY;

        $windowEndDay = isset($rows['cuti_submission_window_end_day']) && is_numeric($rows['cuti_submission_window_end_day'])
            ? max(1, min(31, (int)$rows['cuti_submission_window_end_day']))
            : self::DEFAULT_SUBMISSION_END_DAY;

        $rawMode = strtoupper(trim((string)($rows['cuti_submission_window_mode'] ?? 'SCHEDULED')));
        $windowMode = in_array($rawMode, self::SUBMISSION_MODES, true) ? $rawMode : 'SCHEDULED';

        $rawDailyMode = strtoupper(trim((string)($rows['cuti_daily_quota_mode'] ?? self::DEFAULT_DAILY_QUOTA_MODE)));
        $dailyQuotaMode = in_array($rawDailyMode, self::DAILY_QUOTA_MODES, true)
            ? $rawDailyMode
            : self::DEFAULT_DAILY_QUOTA_MODE;

        $dailyQuotaFixedMax = isset($rows['cuti_daily_quota_fixed_max']) && is_numeric($rows['cuti_daily_quota_fixed_max'])
            ? max(1, min(100, (int)$rows['cuti_daily_quota_fixed_max']))
            : self::DEFAULT_DAILY_QUOTA_FIXED_MAX;

        $dailyQuotaRatioDivisor = isset($rows['cuti_daily_quota_ratio_divisor']) && is_numeric($rows['cuti_daily_quota_ratio_divisor'])
            ? max(1, min(100, (int)$rows['cuti_daily_quota_ratio_divisor']))
            : self::DEFAULT_DAILY_QUOTA_RATIO_DIVISOR;

        $dailyQuotaByLayanan = $this->parseDailyQuotaByLayanan($rows['cuti_daily_quota_by_layanan'] ?? null);

        return [
            'annual_quota'                => $annualQuota,
            'min_tenure_enabled'          => $this->toBool($rows['cuti_min_tenure_enabled'] ?? 'true'),
            'min_tenure_months'           => $minTenureMonths,
            'null_join_date_eligible'     => $this->toBool($rows['cuti_null_join_date_eligible'] ?? 'true'),
            'allow_req_off_below_tenure'  => $this->toBool($rows['cuti_allow_req_off_below_tenure'] ?? 'true'),
            'submission_window_start_day' => $windowStartDay,
            'submission_window_end_day'   => $windowEndDay,
            'submission_window_mode'      => $windowMode,
            'daily_quota_mode'            => $dailyQuotaMode,
            'daily_quota_fixed_max'       => $dailyQuotaFixedMax,
            'daily_quota_ratio_divisor'   => $dailyQuotaRatioDivisor,
            'daily_quota_by_layanan'      => $dailyQuotaByLayanan,
        ];
    }

    /**
     * Hitung batas maksimal pengajuan cuti harian untuk suatu layanan sesuai setting aktif.
     *
     * @return array{mode: string, is_unlimited: bool, max_daily: int|null, has_override: bool, rule_label: string}
     */
    public function resolveDailyQuotaLimit(string $layanan, int $totalNaker, ?array $rules = null): array
    {
        $rules = $rules ?? $this->getRules();
        $layananLabel = trim($layanan);
        $normKey = $this->normalizeLayananKey($layananLabel);
        $byLayanan = is_array($rules['daily_quota_by_layanan'] ?? null) ? $rules['daily_quota_by_layanan'] : [];

        if ($normKey !== '' && isset($byLayanan[$normKey])) {
            $maxDaily = max(1, min(100, (int)$byLayanan[$normKey]));
            return [
                'mode'         => 'LAYANAN_OVERRIDE',
                'is_unlimited' => false,
                'max_daily'    => $maxDaily,
                'has_override' => true,
                'rule_label'   => "Maks {$maxDaily} Orang/Hari (Khusus {$layananLabel})",
            ];
        }

        $mode = strtoupper(trim((string)($rules['daily_quota_mode'] ?? self::DEFAULT_DAILY_QUOTA_MODE)));
        if ($mode === 'UNLIMITED') {
            return [
                'mode'         => 'UNLIMITED',
                'is_unlimited' => true,
                'max_daily'    => null,
                'has_override' => false,
                'rule_label'   => 'Tanpa Batas Harian',
            ];
        }

        if ($mode === 'FIXED') {
            $maxDaily = max(1, min(100, (int)($rules['daily_quota_fixed_max'] ?? self::DEFAULT_DAILY_QUOTA_FIXED_MAX)));
            return [
                'mode'         => 'FIXED',
                'is_unlimited' => false,
                'max_daily'    => $maxDaily,
                'has_override' => false,
                'rule_label'   => "Batas Tetap {$maxDaily} Orang/Hari/Layanan",
            ];
        }

        $divisor = max(1, min(100, (int)($rules['daily_quota_ratio_divisor'] ?? self::DEFAULT_DAILY_QUOTA_RATIO_DIVISOR)));
        $safeTotal = max(1, $totalNaker);
        $maxDaily = max(1, (int)floor($safeTotal / $divisor));
        return [
            'mode'         => 'AUTO_RATIO',
            'is_unlimited' => false,
            'max_daily'    => $maxDaily,
            'has_override' => false,
            'rule_label'   => "Batas 1/{$divisor} dari {$safeTotal} Naker ({$maxDaily} Orang/Hari)",
        ];
    }

    public function normalizeLayananKey(?string $layanan): string
    {
        return strtoupper(preg_replace('/\s+/', ' ', trim((string)$layanan)));
    }

    public function canonicalLayananKey(?string $layanan): string
    {
        $norm = strtolower(preg_replace('/\s+/', ' ', trim((string)$layanan)));
        if ($norm === '' || $norm === '-' || $norm === 'tanpa layanan') {
            return '';
        }

        if (str_contains($norm, 'ichat') || str_contains($norm, 'myicon') || str_contains($norm, 'my icon')) {
            return 'cso_digilive_ichat';
        }
        if (str_contains($norm, 'digilive') && (str_contains($norm, 'dm') || str_contains($norm, 'social media') || preg_match('/\bwa\b|whatsapp/', $norm))) {
            return 'cso_digilive_dm';
        }
        if (str_contains($norm, 'backoffice') || str_contains($norm, 'back office')) {
            return 'cso_back_office';
        }

        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '_', $norm), '_');
        if (in_array($slug, ['inbound', 'outbound', 'email'], true)) {
            return 'cso_' . $slug;
        }
        if (str_starts_with($slug, 'non_cso_middle_management_') && !str_contains($slug, 'koordinator')) {
            return 'non_cso_' . substr($slug, strlen('non_cso_middle_management_'));
        }

        return $slug;
    }

    public function areSameLayanan(?string $first, ?string $second): bool
    {
        $keyA = $this->canonicalLayananKey($first);
        $keyB = $this->canonicalLayananKey($second);
        if ($keyA === '' || $keyB === '') {
            return $keyA === $keyB;
        }

        return $keyA === $keyB;
    }

    /**
     * @return array<string, int>
     */
    private function parseDailyQuotaByLayanan($raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } else {
            $decoded = [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $clean = [];
        foreach ($decoded as $layananName => $val) {
            $key = $this->normalizeLayananKey((string)$layananName);
            if ($key === '' || $val === null || $val === '' || !is_numeric($val)) {
                continue;
            }
            $num = (int)$val;
            if ($num <= 0) {
                continue;
            }
            $clean[$key] = max(1, min(100, $num));
        }
        ksort($clean);
        return $clean;
    }

    /**
     * Evaluasi apakah formulir pengajuan Cuti / Request OFF / CTSK sedang dibuka berdasarkan tanggal WIB dan mode kontrol DC.
     *
     * @return array{is_open: bool, mode: string, start_day: int, end_day: int, today_day: int, in_scheduled_day: bool, date_range_label: string, status_text: string}
     */
    public function evaluateSubmissionWindow(?array $rules = null, ?Carbon $nowWib = null): array
    {
        $rules = $rules ?? $this->getRules();
        $now = ($nowWib ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $todayDay = (int)$now->day;

        $startDay = max(1, min(31, (int)($rules['submission_window_start_day'] ?? self::DEFAULT_SUBMISSION_START_DAY)));
        $endDay = max(1, min(31, (int)($rules['submission_window_end_day'] ?? self::DEFAULT_SUBMISSION_END_DAY)));
        $rawMode = strtoupper(trim((string)($rules['cuti_submission_window_mode'] ?? ($rules['submission_window_mode'] ?? 'SCHEDULED'))));
        $mode = in_array($rawMode, self::SUBMISSION_MODES, true) ? $rawMode : 'SCHEDULED';

        if ($startDay <= $endDay) {
            $inScheduledRange = ($todayDay >= $startDay && $todayDay <= $endDay);
        } else {
            // Mendukung rentang lintas akhir bulan, misal tgl 25 s/d tgl 5
            $inScheduledRange = ($todayDay >= $startDay || $todayDay <= $endDay);
        }

        $dateRangeLabel = ($startDay === $endDay)
            ? "tanggal {$startDay}"
            : "tanggal {$startDay} s/d {$endDay}";

        if ($mode === 'OPEN') {
            $isOpen = true;
            $statusText = "Pengajuan sedang dibuka secara manual oleh Desk Control (jadwal standar: {$dateRangeLabel} WIB).";
        } elseif ($mode === 'CLOSED') {
            $isOpen = false;
            $statusText = "Pengajuan sedang ditutup oleh Desk Control (jadwal standar: {$dateRangeLabel} WIB).";
        } else {
            $isOpen = $inScheduledRange;
            $statusText = $inScheduledRange
                ? "Pengajuan sedang dibuka sesuai jadwal ({$dateRangeLabel} WIB)."
                : "Pengajuan ditutup. Formulir Req OFF / Cuti / CTSK hanya dapat diisi pada {$dateRangeLabel} setiap bulan (hari ini tgl {$todayDay} WIB).";
        }

        return [
            'is_open'          => $isOpen,
            'mode'             => $mode,
            'start_day'        => $startDay,
            'end_day'          => $endDay,
            'today_day'        => $todayDay,
            'in_scheduled_day' => $inScheduledRange,
            'date_range_label' => $dateRangeLabel,
            'status_text'      => $statusText,
        ];
    }

    /**
     * Simpan konfigurasi kuota & aturan kelayakan lalu terapkan ke seluruh naker.
     */
    public function updateRules(array $input, ?int $tahun = null): array
    {
        $map = [
            'annual_quota'                => ['key' => 'cuti_annual_quota', 'type' => 'int', 'min' => 0, 'max' => 60],
            'min_tenure_enabled'          => ['key' => 'cuti_min_tenure_enabled', 'type' => 'bool'],
            'min_tenure_months'           => ['key' => 'cuti_min_tenure_months', 'type' => 'int', 'min' => 0, 'max' => 120],
            'null_join_date_eligible'     => ['key' => 'cuti_null_join_date_eligible', 'type' => 'bool'],
            'allow_req_off_below_tenure'  => ['key' => 'cuti_allow_req_off_below_tenure', 'type' => 'bool'],
            'submission_window_start_day' => ['key' => 'cuti_submission_window_start_day', 'type' => 'int', 'min' => 1, 'max' => 31],
            'submission_window_end_day'   => ['key' => 'cuti_submission_window_end_day', 'type' => 'int', 'min' => 1, 'max' => 31],
            'submission_window_mode'      => ['key' => 'cuti_submission_window_mode', 'type' => 'enum', 'allowed' => self::SUBMISSION_MODES],
            'daily_quota_mode'            => ['key' => 'cuti_daily_quota_mode', 'type' => 'enum', 'allowed' => self::DAILY_QUOTA_MODES],
            'daily_quota_fixed_max'       => ['key' => 'cuti_daily_quota_fixed_max', 'type' => 'int', 'min' => 1, 'max' => 100],
            'daily_quota_ratio_divisor'   => ['key' => 'cuti_daily_quota_ratio_divisor', 'type' => 'int', 'min' => 1, 'max' => 100],
        ];

        $needsQuotaSync = false;
        $quotaAffectingFields = ['annual_quota', 'min_tenure_enabled', 'min_tenure_months', 'null_join_date_eligible'];

        foreach ($map as $field => $cfg) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if (in_array($field, $quotaAffectingFields, true)) {
                $needsQuotaSync = true;
            }
            if ($cfg['type'] === 'bool') {
                $val = $this->toBool($input[$field]) ? 'true' : 'false';
            } elseif ($cfg['type'] === 'enum') {
                $cand = strtoupper(trim((string)$input[$field]));
                $val = in_array($cand, $cfg['allowed'], true) ? $cand : $cfg['allowed'][0];
            } else {
                $val = (string)max($cfg['min'], min($cfg['max'], (int)$input[$field]));
            }
            Setting::updateOrCreate(['key' => $cfg['key']], ['value' => $val]);
        }

        if (array_key_exists('daily_quota_by_layanan', $input)) {
            $cleanOverrides = $this->parseDailyQuotaByLayanan($input['daily_quota_by_layanan']);
            Setting::updateOrCreate(
                ['key' => 'cuti_daily_quota_by_layanan'],
                ['value' => json_encode($cleanOverrides, JSON_UNESCAPED_UNICODE)]
            );
        }

        $rules = $this->getRules();
        if ($needsQuotaSync) {
            $years = $tahun !== null
                ? [$tahun]
                : CutiKuota::distinct()->pluck('tahun')->map(fn($y) => (int)$y)->all();
            if (empty($years)) {
                $years = [(int)Carbon::now('Asia/Jakarta')->year];
            }
            foreach (array_unique($years) as $yr) {
                $this->syncAllKuotas($yr, $rules);
            }
        }

        return $rules;
    }

    public function normalizeName(?string $name): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string)$name)));
    }

    public function resolveUsernameSip(?User $user, string $nama): string
    {
        $email = trim((string)($user?->email ?? ''));
        if ($email !== '') {
            $local = trim(explode('@', $email)[0]);
            if ($local !== '') {
                return strtolower($local);
            }
        }
        $parts = preg_split('/[\s\.\'\-]+/', trim($nama), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($parts)) {
            return '';
        }
        if (count($parts) === 1) {
            return strtolower($parts[0]);
        }
        return strtolower($parts[0] . '.' . end($parts));
    }

    public function resolveLevel(?string $layanan): string
    {
        $upper = strtoupper(trim((string)$layanan));
        if (str_starts_with($upper, 'NON CSO') || in_array($upper, ['SECURITY', 'PRAMULAYAN'], true)) {
            return 'NON CSO';
        }
        return 'CSO';
    }

    public function resolveFingerId(?CutiKuota $kuota, ?User $user): string
    {
        $val = trim((string)($kuota?->finger_id ?? ''));
        if ($val !== '') {
            return $val;
        }
        return trim((string)($user?->finger_id ?? ''));
    }

    public function resolveTeamLeader(?CutiKuota $kuota, ?User $user): string
    {
        $val = trim((string)($kuota?->team_leader ?? ''));
        if ($val !== '') {
            return $val;
        }
        return trim((string)($user?->team_leader ?? ''));
    }

    /**
     * Pastikan nilai layanan/jabatan valid sebagai layanan operasional naker
     * (bukan kosong, tanda '-', rumus Excel, atau 'Tanpa Layanan').
     */
    public function hasOperationalLayanan(?string $layanan): bool
    {
        $clean = trim((string)$layanan);
        if ($clean === '' || $clean === '-' || str_starts_with($clean, '=')) {
            return false;
        }
        if (strcasecmp($clean, 'Tanpa Layanan') === 0) {
            return false;
        }
        return true;
    }

    /**
     * User dianggap naker operasional site HANYA jika memiliki layanan (jabatan) aktif.
     * User tanpa layanan (Admin/TS/Agent dummy atau akun support aplikasi) tidak dihitung ke headcount naker.
     */
    public function isOperationalNakerUser(?User $user): bool
    {
        return $user !== null && $this->hasOperationalLayanan($user->jabatan);
    }

    /**
     * Pastikan baris kuota cuti milik naker operasional, bukan akun support/dummy tanpa layanan.
     */
    public function isOperationalKuota(?CutiKuota $kuota, ?User $matchedUser = null): bool
    {
        if (!$kuota || !$this->hasOperationalLayanan($kuota->layanan)) {
            return false;
        }

        $user = $matchedUser ?? ($kuota->relationLoaded('user')
            ? $kuota->user
            : ($kuota->user_id ? User::find($kuota->user_id) : null));

        // Jika kuota tertaut ke user support/dummy (jabatan kosong) dan tidak punya pemakaian cuti riil -> bukan naker site
        if ($user && !$this->isOperationalNakerUser($user) && (int)$kuota->cuti_diambil === 0 && (int)$kuota->total_ctd === 0) {
            return false;
        }

        return true;
    }

    /**
     * Hapus baris kuota yang tidak terpakai milik akun dummy/support (user tanpa layanan) atau kuota tanpa layanan.
     */
    public function deleteKuotaIfUnusedDummy(CutiKuota $kuota): bool
    {
        $norm = $this->normalizeName($kuota->nama);
        $isUnused = (int)$kuota->cuti_diambil === 0
            && (int)$kuota->total_ctd === 0
            && ($norm === '' || CutiRequest::whereRaw('LOWER(TRIM(nama)) = ?', [$norm])->doesntExist())
            && CutiLabulEntry::where('kuota_id', $kuota->id)->doesntExist();

        if (!$isUnused) {
            return false;
        }

        $kuota->delete();
        return true;
    }

    public function purgeUnusedKuotasForSupportUser(User $user): void
    {
        if ($this->isOperationalNakerUser($user)) {
            return;
        }

        $kuotas = CutiKuota::where('user_id', $user->id)->get();
        foreach ($kuotas as $k) {
            $this->deleteKuotaIfUnusedDummy($k);
        }
    }

    /**
     * Normalisasi nilai Jenis Kelamin (JK) ke standar kanonik PRIA / WANITA.
     */
    public function normalizeGender(?string $raw): ?string
    {
        $g = strtoupper(trim((string)$raw));
        if ($g === '' || $g === '-' || $g === '0') {
            return null;
        }
        if (in_array($g, ['PRIA', 'L', 'LAKI-LAKI', 'LAKI LAKI', 'M', 'MALE'], true)) {
            return 'PRIA';
        }
        if (in_array($g, ['WANITA', 'P', 'W', 'PEREMPUAN', 'F', 'FEMALE'], true)) {
            return 'WANITA';
        }
        return null;
    }

    public function resolveGender(?CutiKuota $kuota = null, ?User $user = null): ?string
    {
        return $this->normalizeGender($kuota?->gender) ?: $this->normalizeGender($user?->gender);
    }

    /**
     * Tentukan role aplikasi default berdasarkan layanan/jabatan naker.
     */
    public function resolveRoleFromLayanan(?string $layanan): string
    {
        $upper = strtoupper(trim((string)$layanan));
        if ($upper === '') {
            return 'Agent';
        }
        if (str_contains($upper, 'DESK CONTROL')) {
            return 'DC';
        }
        if (str_contains($upper, 'TECHNICAL SUPPORT')) {
            return 'TS';
        }
        if (
            str_contains($upper, 'HEAD OF SITE')
            || str_contains($upper, 'KOORDINATOR OPERASIONAL')
            || str_contains($upper, 'KOORDINATOR QUALITY ASSURANCE')
        ) {
            return 'SPV';
        }
        if (str_starts_with($upper, 'NON CSO')) {
            return 'Management';
        }
        if (str_contains($upper, 'PRAMULAYAN') || str_contains($upper, 'SECURITY')) {
            return 'Non-CSO';
        }
        return 'Agent';
    }

    public function resolveUserLayanan(?User $user, ?string $fallback = null): string
    {
        $fb = trim((string)$fallback);
        if ($this->hasOperationalLayanan($fb)) {
            return $fb;
        }
        $jab = trim((string)($user?->jabatan ?? ''));
        if ($this->hasOperationalLayanan($jab)) {
            return $jab;
        }
        return '';
    }

    public function resolveMatchedUser(string $nama, ?User $hintUser = null): ?User
    {
        if ($hintUser) {
            return $hintUser;
        }
        $norm = $this->normalizeName($nama);
        if ($norm === '') {
            return null;
        }
        return User::with('roles')->whereRaw('LOWER(TRIM(name)) = ?', [$norm])->first();
    }

    public function parseJoinDate(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if ($raw instanceof \DateTimeInterface) {
            return Carbon::instance($raw)->format('Y-m-d');
        }

        $str = trim((string)$raw);
        if ($str === '' || $str === '-') {
            return null;
        }

        if (is_numeric($raw) && (float)$raw > 20000 && (float)$raw < 90000) {
            try {
                if (class_exists(ExcelDate::class)) {
                    return Carbon::instance(ExcelDate::excelToDateTimeObject((float)$raw))->format('Y-m-d');
                }
                // Rumus standar serial tanggal Excel (epoch 1900; 25569 = 1970-01-01)
                $unixSeconds = (int)round(((float)$raw - 25569) * 86400);
                return Carbon::createFromTimestampUTC($unixSeconds)->format('Y-m-d');
            } catch (\Throwable) {
                // fallback ke parser standar
            }
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $str);
                if ($dt !== false) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable) {
                // lanjut format lain
            }
        }

        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Evaluasi apakah naker memenuhi syarat masa kerja minimal untuk mendapat jatah cuti.
     */
    public function evaluateEligibility(
        mixed $joinDate,
        ?array $rules = null,
        ?Carbon $asOf = null,
        bool $isBelowManual = false,
        ?int $customHak = null
    ): array {
        $rules = $rules ?? $this->getRules();
        $asOf = ($asOf ? $asOf->copy() : Carbon::today())->startOfDay();
        $joinStr = $this->parseJoinDate($joinDate);
        $minMonths = (int)$rules['min_tenure_months'];
        $annualQuota = (int)$rules['annual_quota'];

        if ($isBelowManual) {
            return [
                'eligible'      => false,
                'hak_cuti'      => 0,
                'is_custom'     => false,
                'join_date'     => $joinStr,
                'tenure_months' => $joinStr ? $this->calcCompletedMonths($joinStr, $asOf) : null,
                'tenure_label'  => $joinStr ? $this->formatTenureLabel($joinStr, $asOf) : 'Belum 1 Tahun',
                'reason'        => 'Ditandai belum bekerja 1 tahun (belum mendapat kuota cuti)',
            ];
        }

        if ($customHak !== null) {
            $hak = max(0, min(60, (int)$customHak));
            $eligible = $hak > 0;
            $tenureLabel = $joinStr ? $this->formatTenureLabel($joinStr, $asOf) : 'Penyesuaian Manual';
            return [
                'eligible'      => $eligible,
                'hak_cuti'      => $hak,
                'is_custom'     => ($hak !== $annualQuota),
                'join_date'     => $joinStr,
                'tenure_months' => $joinStr ? $this->calcCompletedMonths($joinStr, $asOf) : null,
                'tenure_label'  => $tenureLabel,
                'reason'        => $hak === 0
                    ? 'Kuota disesuaikan menjadi 0 hari (tidak dapat mengajukan cuti)'
                    : "Jatah kuota disesuaikan menjadi {$hak} hari/tahun",
            ];
        }

        if (!$rules['min_tenure_enabled'] || $minMonths <= 0) {
            return [
                'eligible'      => true,
                'hak_cuti'      => $annualQuota,
                'is_custom'     => false,
                'join_date'     => $joinStr,
                'tenure_months' => $joinStr ? $this->calcCompletedMonths($joinStr, $asOf) : null,
                'tenure_label'  => $joinStr ? $this->formatTenureLabel($joinStr, $asOf) : '>= 1 Tahun',
                'reason'        => 'Syarat minimal masa kerja tidak diaktifkan',
            ];
        }

        if ($joinStr === null) {
            $eligible = (bool)$rules['null_join_date_eligible'];
            return [
                'eligible'      => $eligible,
                'hak_cuti'      => $eligible ? $annualQuota : 0,
                'is_custom'     => false,
                'join_date'     => null,
                'tenure_months' => null,
                'tenure_label'  => $eligible ? '>= 1 Tahun (Standar)' : 'Belum Diisi',
                'reason'        => $eligible
                    ? 'Mengikuti kuota standar naker'
                    : "TMT belum diisi (wajib minimal {$minMonths} bulan masa kerja)",
            ];
        }

        $joinCarbon = Carbon::parse($joinStr)->startOfDay();
        if ($joinCarbon->gt($asOf)) {
            return [
                'eligible'      => false,
                'hak_cuti'      => 0,
                'is_custom'     => false,
                'join_date'     => $joinStr,
                'tenure_months' => 0,
                'tenure_label'  => '0 hr',
                'reason'        => "Tanggal masuk ({$joinStr}) belum aktif, minimal masa kerja {$minMonths} bulan",
            ];
        }

        $months = $this->calcCompletedMonths($joinStr, $asOf);
        $label = $this->formatTenureLabel($joinStr, $asOf);
        $eligible = $months >= $minMonths;

        return [
            'eligible'      => $eligible,
            'hak_cuti'      => $eligible ? $annualQuota : 0,
            'is_custom'     => false,
            'join_date'     => $joinStr,
            'tenure_months' => $months,
            'tenure_label'  => $label,
            'reason'        => $eligible
                ? "Memenuhi syarat ({$label} >= {$minMonths} bln)"
                : "Masa kerja {$label}, belum mencapai minimal {$minMonths} bln",
        ];
    }

    public function computeStatusLabel(bool $eligible, int $sisaCuti): string
    {
        if (!$eligible) {
            return 'BELUM MEMENUHI MASA KERJA';
        }
        return ($sisaCuti <= 2) ? 'CUTI HAMPIR HABIS' : 'SISA CUTI AMAN';
    }

    public function ensureKuotaForNaker(
        string $nama,
        ?User $hintUser = null,
        ?string $layanan = null,
        ?int $tahun = null,
        ?array $rules = null
    ): CutiKuota {
        $tahun = $tahun ?? (int)Carbon::now('Asia/Jakarta')->year;
        $rules = $rules ?? $this->getRules();
        $matchedUser = $this->resolveMatchedUser($nama, $hintUser);
        $norm = $this->normalizeName($matchedUser?->name ?: $nama);

        $kuota = CutiKuota::where('tahun', $tahun)
            ->where(function ($q) use ($matchedUser, $norm) {
                if ($matchedUser) {
                    $q->where('user_id', $matchedUser->id);
                    if ($norm !== '') {
                        $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                    }
                } elseif ($norm !== '') {
                    $q->whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            })
            ->first();

        $priorKuota = !$kuota
            ? CutiKuota::where('tahun', '<', $tahun)
                ->where(function ($q) use ($matchedUser, $norm) {
                    if ($matchedUser) {
                        $q->where('user_id', $matchedUser->id);
                        if ($norm !== '') {
                            $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                        }
                    } elseif ($norm !== '') {
                        $q->whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                    }
                })
                ->orderByDesc('tahun')
                ->first()
            : null;

        $resolvedLayanan = $this->resolveUserLayanan($matchedUser, $layanan ?: ($kuota?->layanan ?: $priorKuota?->layanan));
        if ($resolvedLayanan === '') {
            $resolvedLayanan = trim((string)($layanan ?: ($kuota?->layanan ?: $priorKuota?->layanan ?: '')));
        }
        $resolvedJoinDate = $this->parseJoinDate($matchedUser?->join_date ?? $kuota?->join_date ?? $priorKuota?->join_date);
        $resolvedFinger = trim((string)($kuota?->finger_id ?: $matchedUser?->finger_id ?: $priorKuota?->finger_id ?: '')) ?: null;
        $resolvedTl = trim((string)($kuota?->team_leader ?: $matchedUser?->team_leader ?: $priorKuota?->team_leader ?: '')) ?: null;
        $isBelowManual = (bool)($kuota?->is_below_min_tenure ?? $priorKuota?->is_below_min_tenure ?? false);
        $customHak = $kuota?->custom_hak_cuti !== null
            ? (int)$kuota->custom_hak_cuti
            : ($priorKuota?->custom_hak_cuti !== null ? (int)$priorKuota->custom_hak_cuti : null);
        $resYear = $matchedUser?->resigned_year ?: ($kuota?->resigned_year ?: $priorKuota?->resigned_year);
        $resMonth = $matchedUser?->resigned_month ?: ($kuota?->resigned_month ?: $priorKuota?->resigned_month);
        $isResigned = (bool)($resYear && $resMonth);

        $eval = $this->evaluateEligibility($resolvedJoinDate, $rules, null, $isBelowManual, $customHak);
        $expectedHak = (int)$eval['hak_cuti'];

        if (!$kuota) {
            $status = $this->computeStatusLabel($eval['eligible'], $expectedHak);
            $resolvedGender = $this->normalizeGender($matchedUser?->gender) ?: $this->normalizeGender($priorKuota?->gender);
            return CutiKuota::create([
                'user_id'             => $matchedUser?->id ?? $priorKuota?->user_id,
                'nama'                => trim($matchedUser?->name ?: ($priorKuota?->nama ?: $nama)),
                'site'                => $priorKuota?->site ?: 'SMG',
                'gender'              => $resolvedGender,
                'layanan'             => $resolvedLayanan,
                'finger_id'           => $resolvedFinger,
                'team_leader'         => $resolvedTl,
                'join_date'           => $resolvedJoinDate,
                'is_below_min_tenure' => $isBelowManual,
                'custom_hak_cuti'     => $customHak,
                'tahun'               => $tahun,
                'hak_cuti'            => $expectedHak,
                'cuti_diambil'        => 0,
                'sisa_cuti'           => $expectedHak,
                'status_cuti'         => $status,
                'keterangan'          => $status,
                'kehadiran_pct'       => $priorKuota?->kehadiran_pct ?? 100.00,
                'ketepatan_hadir_pct' => $priorKuota?->ketepatan_hadir_pct ?? 100.00,
                'total_late_minutes'  => $priorKuota?->total_late_minutes ?? 0,
                'total_ctd'           => 0,
                'is_resigned'         => $isResigned,
                'resigned_year'       => $resYear ?: null,
                'resigned_month'      => $resMonth ?: null,
            ]);
        }

        $dirty = false;
        $currentKuotaJoin = $this->parseJoinDate($kuota->join_date);
        if ($matchedUser && $matchedUser->join_date && $currentKuotaJoin !== $resolvedJoinDate) {
            $kuota->join_date = $resolvedJoinDate;
            $dirty = true;
        } elseif ($matchedUser && !$matchedUser->join_date && $currentKuotaJoin) {
            $matchedUser->join_date = $currentKuotaJoin;
            $matchedUser->save();
            $eval = $this->evaluateEligibility($currentKuotaJoin, $rules, null, $isBelowManual, $customHak);
            $expectedHak = (int)$eval['hak_cuti'];
        }
        if ($matchedUser && empty($kuota->finger_id) && !empty($matchedUser->finger_id)) {
            $kuota->finger_id = $matchedUser->finger_id;
            $dirty = true;
        }
        if ($matchedUser && empty($kuota->team_leader) && !empty($matchedUser->team_leader)) {
            $kuota->team_leader = $matchedUser->team_leader;
            $dirty = true;
        }

        $diambil = max(0, (int)$kuota->cuti_diambil);
        $expectedSisa = max(0, $expectedHak - $diambil);
        $expectedStatus = $this->computeStatusLabel($eval['eligible'], $expectedSisa);

        if (
            (int)$kuota->hak_cuti !== $expectedHak
            || (int)$kuota->sisa_cuti !== $expectedSisa
            || $kuota->status_cuti !== $expectedStatus
        ) {
            $kuota->hak_cuti = $expectedHak;
            $kuota->sisa_cuti = $expectedSisa;
            $kuota->status_cuti = $expectedStatus;
            $kuota->keterangan = $expectedStatus;
            $dirty = true;
        }
        if ($matchedUser && !$kuota->user_id) {
            $kuota->user_id = $matchedUser->id;
            $dirty = true;
        }
        if ($matchedUser && !empty(trim((string)$matchedUser->jabatan)) && $kuota->layanan !== trim((string)$matchedUser->jabatan)) {
            $kuota->layanan = trim((string)$matchedUser->jabatan);
            $dirty = true;
        }
        $targetGender = $this->normalizeGender($matchedUser?->gender) ?: $this->normalizeGender($kuota->gender);
        if ($targetGender !== null && $kuota->gender !== $targetGender) {
            $kuota->gender = $targetGender;
            $dirty = true;
        }
        if ($isResigned && (!(bool)$kuota->is_resigned || (int)$kuota->resigned_year !== (int)$resYear || (int)$kuota->resigned_month !== (int)$resMonth)) {
            $kuota->is_resigned = true;
            $kuota->resigned_year = (int)$resYear;
            $kuota->resigned_month = (int)$resMonth;
            $dirty = true;
        }
        if ($dirty) {
            $kuota->save();
        }

        return $kuota;
    }

    public function syncAllKuotas(?int $tahun = null, ?array $rules = null): void
    {
        $tahun = $tahun ?? (int)Carbon::now('Asia/Jakarta')->year;
        $rules = $rules ?? $this->getRules();

        $users = User::with('roles')->get();
        $userById = [];
        $userByNormName = [];
        foreach ($users as $u) {
            $userById[$u->id] = $u;
            $n = $this->normalizeName($u->name);
            if ($n !== '') {
                $userByNormName[$n] = $u;
            }
        }

        // 1. Sinkronkan seluruh baris CutiKuota eksisting dengan rules & join_date terbaru
        $existing = CutiKuota::where('tahun', $tahun)->get();
        $seenUserIds = [];
        $seenNormNames = [];

        foreach ($existing as $k) {
            $matchedUser = $k->user_id ? ($userById[$k->user_id] ?? null) : null;
            $norm = $this->normalizeName($k->nama);
            if (!$matchedUser && $norm !== '') {
                $matchedUser = $userByNormName[$norm] ?? null;
            }

            // Bersihkan baris kuota yang ternyata milik akun support/dummy (user tanpa layanan) atau tanpa layanan valid bila belum terpakai
            if (!$this->hasOperationalLayanan($k->layanan) || ($matchedUser && !$this->isOperationalNakerUser($matchedUser))) {
                if ($this->deleteKuotaIfUnusedDummy($k)) {
                    continue;
                }
            }

            $joinDate = $this->parseJoinDate($matchedUser?->join_date ?? $k->join_date);
            $customHak = $k->custom_hak_cuti !== null ? (int)$k->custom_hak_cuti : null;
            $eval = $this->evaluateEligibility($joinDate, $rules, null, (bool)$k->is_below_min_tenure, $customHak);
            $expectedHak = (int)$eval['hak_cuti'];
            $diambil = max(0, (int)$k->cuti_diambil);
            $expectedSisa = max(0, $expectedHak - $diambil);
            $expectedStatus = $this->computeStatusLabel($eval['eligible'], $expectedSisa);

            $dirty = false;
            if ($matchedUser && !$k->user_id) {
                $k->user_id = $matchedUser->id;
                $dirty = true;
            }
            if ($matchedUser && empty($k->finger_id) && !empty($matchedUser->finger_id)) {
                $k->finger_id = $matchedUser->finger_id;
                $dirty = true;
            }
            if ($matchedUser && empty($k->team_leader) && !empty($matchedUser->team_leader)) {
                $k->team_leader = $matchedUser->team_leader;
                $dirty = true;
            }
            if ($this->parseJoinDate($k->join_date) !== $joinDate) {
                $k->join_date = $joinDate;
                $dirty = true;
            }
            if ((int)$k->hak_cuti !== $expectedHak || (int)$k->sisa_cuti !== $expectedSisa || $k->status_cuti !== $expectedStatus) {
                $k->hak_cuti = $expectedHak;
                $k->sisa_cuti = $expectedSisa;
                $k->status_cuti = $expectedStatus;
                $k->keterangan = $expectedStatus;
                $dirty = true;
            }
            if ($matchedUser && $matchedUser->resigned_year && $matchedUser->resigned_month) {
                if (!(bool)$k->is_resigned || (int)$k->resigned_year !== (int)$matchedUser->resigned_year || (int)$k->resigned_month !== (int)$matchedUser->resigned_month) {
                    $k->is_resigned = true;
                    $k->resigned_year = (int)$matchedUser->resigned_year;
                    $k->resigned_month = (int)$matchedUser->resigned_month;
                    $dirty = true;
                }
            } elseif ($matchedUser && $k->is_resigned && $k->resigned_year && $k->resigned_month && !$matchedUser->resigned_year) {
                $matchedUser->resigned_year = (int)$k->resigned_year;
                $matchedUser->resigned_month = (int)$k->resigned_month;
                $matchedUser->resigned_at = $matchedUser->resigned_at ?: now();
                $matchedUser->save();
            }
            if ($matchedUser && !empty(trim((string)$matchedUser->jabatan)) && $k->layanan !== trim((string)$matchedUser->jabatan)) {
                $k->layanan = trim((string)$matchedUser->jabatan);
                $dirty = true;
            }
            $syncedGender = $this->normalizeGender($matchedUser?->gender) ?: $this->normalizeGender($k->gender);
            if ($syncedGender !== null && $k->gender !== $syncedGender) {
                $k->gender = $syncedGender;
                $dirty = true;
            }
            if ($dirty) {
                $k->save();
            }

            if ($k->user_id) $seenUserIds[$k->user_id] = true;
            if ($norm !== '') $seenNormNames[$norm] = true;
        }

        // 2. Pastikan seluruh user naker operasional (punya layanan & belum tereliminasi di awal tahun target) juga memiliki baris kuota
        foreach ($users as $u) {
            if (!$this->isOperationalNakerUser($u)) {
                continue;
            }
            if ($this->isPeriodAfterResign($tahun, 1, $u->resigned_year, $u->resigned_month)) {
                continue;
            }
            $norm = $this->normalizeName($u->name);
            if (isset($seenUserIds[$u->id]) || ($norm !== '' && isset($seenNormNames[$norm]))) {
                continue;
            }

            $this->ensureKuotaForNaker($u->name, $u, $u->jabatan, $tahun, $rules);
            $seenUserIds[$u->id] = true;
            if ($norm !== '') $seenNormNames[$norm] = true;
        }

        // 3. Wariskan naker non-user aktif (belum tereliminasi sebelum tahun target) dari import historis
        $priorRows = CutiKuota::where('tahun', '<', $tahun)->orderByDesc('tahun')->get();
        foreach ($priorRows as $pr) {
            if (!$this->hasOperationalLayanan($pr->layanan)) {
                continue;
            }
            if ($this->isPeriodAfterResign($tahun, 1, $pr->resigned_year, $pr->resigned_month)) {
                continue;
            }
            $norm = $this->normalizeName($pr->nama);
            if (($pr->user_id && isset($seenUserIds[$pr->user_id])) || ($norm !== '' && isset($seenNormNames[$norm]))) {
                continue;
            }
            $matchedUser = $pr->user_id ? ($userById[$pr->user_id] ?? null) : ($norm !== '' ? ($userByNormName[$norm] ?? null) : null);
            if ($matchedUser && !$this->isOperationalNakerUser($matchedUser)) {
                continue;
            }
            if ($matchedUser && $this->isPeriodAfterResign($tahun, 1, $matchedUser->resigned_year, $matchedUser->resigned_month)) {
                continue;
            }
            $this->ensureKuotaForNaker($pr->nama, $matchedUser, $pr->layanan, $tahun, $rules);
            if ($pr->user_id) $seenUserIds[$pr->user_id] = true;
            if ($norm !== '') $seenNormNames[$norm] = true;
        }
    }

    public function evaluateKuota(CutiKuota $kuota, ?array $rules = null, ?Carbon $asOf = null): array
    {
        return $this->evaluateEligibility(
            $kuota->join_date,
            $rules,
            $asOf,
            (bool)$kuota->is_below_min_tenure,
            $kuota->custom_hak_cuti !== null ? (int)$kuota->custom_hak_cuti : null
        );
    }

    public function decorateKuotaForApi(
        CutiKuota $kuota,
        ?array $rules = null,
        ?User $matchedUser = null,
        ?CutiLabulEntry $periodLabulEntry = null,
        bool $strictPeriodScope = false
    ): array {
        $rules = $rules ?? $this->getRules();
        $eval = $this->evaluateKuota($kuota, $rules);
        $user = $matchedUser ?: ($kuota->relationLoaded('user') ? $kuota->getRelation('user') : null);

        $arr = $kuota->toArray();
        unset($arr['user']);
        $arr['gender'] = $this->resolveGender($kuota, $user);
        $arr['join_date'] = $eval['join_date'];
        $arr['is_below_min_tenure'] = (bool)$kuota->is_below_min_tenure;
        $arr['custom_hak_cuti'] = $kuota->custom_hak_cuti !== null ? (int)$kuota->custom_hak_cuti : null;
        $arr['is_custom_quota'] = $eval['is_custom'];
        $arr['eligible_cuti'] = $eval['eligible'];
        $arr['tenure_months'] = $eval['tenure_months'];
        $arr['tenure_label'] = $eval['tenure_label'];
        $arr['eligibility_reason'] = $eval['reason'];
        $arr['username_sip'] = $this->resolveUsernameSip($user, (string)$kuota->nama);
        $arr['finger_id'] = $this->resolveFingerId($kuota, $user);
        $arr['level'] = $this->resolveLevel((string)$kuota->layanan);
        $arr['team_leader'] = $this->resolveTeamLeader($kuota, $user);

        if ($periodLabulEntry !== null) {
            $khdPct = round((float)$periodLabulEntry->kehadiran_pct, 2);
            $ktpPct = round((float)$periodLabulEntry->ketepatan_hadir_pct, 2);
            $lateMin = (int)$periodLabulEntry->total_late_minutes;
            $monthName = LabulImportService::MONTH_NAMES_ID[(int)$periodLabulEntry->bulan] ?? (string)$periodLabulEntry->bulan;
            $labulPeriodLabel = "{$monthName} {$periodLabulEntry->tahun}";
        } else {
            $khdPct = $strictPeriodScope ? 100.0 : round((float)($kuota->kehadiran_pct ?? 100.0), 2);
            $ktpPct = $strictPeriodScope ? 100.0 : round((float)($kuota->ketepatan_hadir_pct ?? 100.0), 2);
            $lateMin = $strictPeriodScope ? 0 : (int)($kuota->total_late_minutes ?? 0);
            $labulPeriodLabel = null;
        }

        $eligibleAttendance = ($khdPct >= 100.0 && $ktpPct >= 100.0);
        $eligibleReqOff = (($eval['eligible'] || (bool)$rules['allow_req_off_below_tenure']) && $eligibleAttendance);

        $arr['kehadiran_pct'] = $khdPct;
        $arr['ketepatan_hadir_pct'] = $ktpPct;
        $arr['total_late_minutes'] = $lateMin;
        $arr['labul_has_entry'] = $periodLabulEntry !== null;
        $arr['labul_tahun'] = $periodLabulEntry ? (int)$periodLabulEntry->tahun : null;
        $arr['labul_bulan'] = $periodLabulEntry ? (int)$periodLabulEntry->bulan : null;
        $arr['labul_period_label'] = $labulPeriodLabel;
        $arr['labul_site'] = $periodLabulEntry?->site;
        $arr['eligible_cuti_attendance'] = $eligibleAttendance;
        $arr['eligible_req_off_attendance'] = $eligibleAttendance;
        $arr['eligible_cuti_tahunan'] = $eval['eligible'];
        $arr['eligible_req_off'] = $eligibleReqOff;
        $periodSuffix = $labulPeriodLabel ? " pada Labul {$labulPeriodLabel}" : '';
        $attendanceReason = $eligibleAttendance
            ? null
            : "Kehadiran ({$khdPct}%) & Ketepatan Hadir ({$ktpPct}%){$periodSuffix} belum 100% — tidak dapat mengajukan Request OFF, hanya dapat mengambil Cuti Tahunan.";
        $arr['cuti_attendance_ineligible_reason'] = $attendanceReason;
        $arr['req_off_ineligible_reason'] = $attendanceReason
            ?? ($eligibleReqOff ? null : "Masa kerja belum memenuhi syarat minimal ({$eval['reason']}).");

        $resYear = $kuota->resigned_year ?: $user?->resigned_year;
        $resMonth = $kuota->resigned_month ?: $user?->resigned_month;
        $isResigned = (bool)($kuota->is_resigned || ($resYear && $resMonth));
        $history = is_array($user?->ploting_history) ? array_values($user->ploting_history) : [];
        $reversedHistory = array_reverse($history);
        $latestMutation = null;
        foreach ($reversedHistory as $h) {
            $ev = strtolower((string)($h['event_type'] ?? ''));
            if (in_array($ev, ['layanan_changed', 'role_changed', 'role_and_layanan_changed', 'resign'], true)
                || (!empty($h['from_jabatan']) && !empty($h['to_jabatan']) && strcasecmp((string)$h['from_jabatan'], (string)$h['to_jabatan']) !== 0)) {
                $latestMutation = $h;
                break;
            }
        }

        $resMeta = $this->resolveResignMetadata($user, $kuota);

        $arr['is_resigned'] = $resMeta['is_resigned'];
        $arr['eliminated_now'] = $resMeta['eliminated_now'];
        $arr['resign_category'] = $resMeta['resign_category'];
        $arr['resign_reason'] = $resMeta['resign_reason'];
        $arr['effective_date'] = $resMeta['effective_date'];
        $arr['resigned_year'] = $resMeta['resigned_year'];
        $arr['resigned_month'] = $resMeta['resigned_month'];
        $arr['resign_effective_label'] = $resMeta['resign_effective_label'];
        $arr['mutation_count'] = count($history);
        $arr['latest_mutation'] = $latestMutation;
        $arr['ploting_history_preview'] = array_slice($reversedHistory, 0, 5);

        return $arr;
    }

    /**
     * Ringkasan metadata status resign / akan resign / pemutusan mendadak milik naker.
     */
    public function resolveResignMetadata(?User $user, ?CutiKuota $kuota = null, ?Carbon $nowWib = null): array
    {
        $now = ($nowWib ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $resYear = $kuota?->resigned_year ?: $user?->resigned_year;
        $resMonth = $kuota?->resigned_month ?: $user?->resigned_month;
        $isResigned = (bool)(($kuota && $kuota->is_resigned) || ($resYear && $resMonth));
        $eliminatedNow = ($resYear && $resMonth)
            ? $this->isPeriodAfterResign((int)$now->year, (int)$now->month, (int)$resYear, (int)$resMonth)
            : false;

        $category = null;
        $effectiveDate = null;
        if ($isResigned) {
            $history = is_array($user?->ploting_history) ? array_values($user->ploting_history) : [];
            for ($i = count($history) - 1; $i >= 0; $i--) {
                $h = $history[$i];
                $ev = strtolower((string)($h['event_type'] ?? ''));
                if ($ev === 'reactivated') {
                    break;
                }
                if ($ev === 'pemutusan_mendadak') {
                    $category = 'pemutusan_mendadak';
                    $effectiveDate = $h['effective_date'] ?? null;
                    break;
                }
                if ($ev === 'resign') {
                    $storedCat = $h['resign_category'] ?? null;
                    $effectiveDate = $h['effective_date'] ?? null;
                    if ($storedCat === 'pemutusan_mendadak') {
                        $category = 'pemutusan_mendadak';
                    } elseif ($storedCat === 'akan_resign') {
                        $category = $eliminatedNow ? 'sudah_resign' : 'akan_resign';
                    } elseif ($storedCat === 'sudah_resign') {
                        $category = 'sudah_resign';
                    }
                    break;
                }
            }

            if ($category === null) {
                $reasonUpper = strtoupper((string)($user?->resign_reason ?? ''));
                if (str_contains($reasonUpper, 'PEMUTUSAN')) {
                    $category = 'pemutusan_mendadak';
                } else {
                    $category = $eliminatedNow ? 'sudah_resign' : 'akan_resign';
                }
            }
        }

        return [
            'is_resigned'            => $isResigned,
            'eliminated_now'         => $eliminatedNow,
            'resign_category'        => $category,
            'resigned_year'          => $resYear ? (int)$resYear : null,
            'resigned_month'         => $resMonth ? (int)$resMonth : null,
            'resign_effective_label' => ($resYear && $resMonth)
                ? $this->formatNextMonthLabel((int)$resYear, (int)$resMonth)
                : null,
            'resign_reason'          => $user?->resign_reason,
            'effective_date'         => $effectiveDate,
        ];
    }

    /**
     * Cek apakah target (year, month) berada sesudah bulan resign (sehingga naker tereliminasi).
     */
    public function isPeriodAfterResign(int $targetYear, int $targetMonth, ?int $resignedYear, ?int $resignedMonth): bool
    {
        if (!$resignedYear || !$resignedMonth) {
            return false;
        }
        return ($targetYear * 12 + $targetMonth) > ($resignedYear * 12 + $resignedMonth);
    }

    /**
     * Cek apakah CutiKuota tereliminasi untuk monitoring tahun target berdasarkan tanggal WIB saat ini.
     */
    public function isKuotaEliminatedForMonitoringYear(
        CutiKuota $kuota,
        ?User $matchedUser,
        int $tahun,
        ?Carbon $nowWib = null
    ): bool {
        $resYear = $kuota->resigned_year ?: $matchedUser?->resigned_year;
        $resMonth = $kuota->resigned_month ?: $matchedUser?->resigned_month;
        if (!$resYear || !$resMonth) {
            return false;
        }

        if ($tahun > $resYear) {
            return true;
        }
        if ($tahun < $resYear) {
            return false;
        }

        $now = ($nowWib ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        return ($now->year * 12 + $now->month) > ($resYear * 12 + $resMonth);
    }

    /**
     * Tambahkan entri event mutasi/layanan/resign ke JSON ploting_history milik User.
     */
    public function appendUserPlotingHistory(User $user, array $entry, bool $saveImmediately = false): void
    {
        $history = is_array($user->ploting_history) ? array_values($user->ploting_history) : [];

        $normalized = [
            'event_type'      => $entry['event_type'] ?? 'layanan_changed',
            'resign_category' => $entry['resign_category'] ?? null,
            'source'          => $entry['source'] ?? 'system',
            'from_jabatan'    => $entry['from_jabatan'] ?? null,
            'to_jabatan'      => $entry['to_jabatan'] ?? null,
            'from_role'       => $entry['from_role'] ?? null,
            'to_role'         => $entry['to_role'] ?? null,
            'from_tl'         => $entry['from_tl'] ?? null,
            'to_tl'           => $entry['to_tl'] ?? null,
            'resigned_year'   => $entry['resigned_year'] ?? null,
            'resigned_month'  => $entry['resigned_month'] ?? null,
            'period_label'    => $entry['period_label'] ?? null,
            'effective_from'  => $entry['effective_from'] ?? null,
            'effective_date'  => $entry['effective_date'] ?? null,
            'schedule_id'     => $entry['schedule_id'] ?? null,
            'notes'           => $entry['notes'] ?? null,
            'changed_by'      => $entry['changed_by'] ?? null,
            'changed_at'      => $entry['changed_at'] ?? now()->toIso8601String(),
        ];

        // Hindari duplikasi persis untuk event resign/jadwal pada periode & kategori yang sama
        $last = end($history);
        if (is_array($last)
            && ($last['event_type'] ?? '') === $normalized['event_type']
            && ($last['resign_category'] ?? null) === $normalized['resign_category']
            && ($last['period_label'] ?? null) === $normalized['period_label']
            && ($last['effective_from'] ?? null) === $normalized['effective_from']
            && ($last['from_jabatan'] ?? null) === $normalized['from_jabatan']
            && ($last['to_jabatan'] ?? null) === $normalized['to_jabatan']
            && (int)($last['schedule_id'] ?? 0) === (int)($normalized['schedule_id'] ?? 0)) {
            return;
        }

        $history[] = $normalized;
        $user->ploting_history = $history;
        if ($saveImmediately) {
            $user->save();
        }
    }

    /**
     * Tandai naker sebagai RESIGN / AKAN RESIGN / PEMUTUSAN MENDADAK dan tereliminasi mulai bulan target.
     */
    public function markNakerResigned(
        ?User $user,
        string $nama,
        int $resYear,
        int $resMonth,
        string $source = 'jadwal_final',
        ?int $scheduleId = null,
        ?string $changedBy = null,
        ?string $notes = null,
        ?string $resignCategory = null,
        ?string $effectiveDate = null
    ): void {
        $curLabel = $this->formatMonthYearLabel($resYear, $resMonth);
        $effLabel = $this->formatNextMonthLabel($resYear, $resMonth);
        $category = in_array($resignCategory, ['sudah_resign', 'akan_resign', 'pemutusan_mendadak'], true)
            ? $resignCategory
            : null;
        $isManual = $source === 'manual_dc';

        if ($notes !== null && trim($notes) !== '') {
            $reason = trim($notes);
        } elseif ($category === 'pemutusan_mendadak') {
            $reason = "Pemutusan mendadak oleh perusahaan; efektif non-aktif mulai {$effLabel}.";
        } elseif ($category === 'sudah_resign') {
            $reason = "Sudah resign; non-aktif dan tereliminasi mulai {$effLabel}.";
        } elseif ($category === 'akan_resign') {
            $reason = "Akan resign (terjadwal); tereliminasi otomatis mulai {$effLabel}.";
        } else {
            $reason = "Tertanda RESIGN pada {$curLabel}; tereliminasi otomatis mulai {$effLabel}.";
        }

        $eventType = $category === 'pemutusan_mendadak' ? 'pemutusan_mendadak' : 'resign';
        $toJabatanLabel = $category === 'pemutusan_mendadak' ? 'PEMUTUSAN MENDADAK' : 'RESIGN';
        $toRoleLabel = $category === 'pemutusan_mendadak' ? 'PEMUTUSAN MENDADAK' : 'RESIGN';
        $nowWib = Carbon::now('Asia/Jakarta');
        $eliminatedNow = $this->isPeriodAfterResign((int)$nowWib->year, (int)$nowWib->month, $resYear, $resMonth);

        if ($user) {
            $existingYm = ($user->resigned_year && $user->resigned_month)
                ? ($user->resigned_year * 12 + $user->resigned_month)
                : 0;
            $newYm = $resYear * 12 + $resMonth;

            if ($isManual || $existingYm === 0 || $newYm <= $existingYm || $existingYm < $newYm) {
                $user->resigned_year = $resYear;
                $user->resigned_month = $resMonth;
                $user->resigned_at = now();
                $user->resign_reason = $reason;
            }

            $alreadyLogged = !$isManual && collect($user->ploting_history ?? [])->contains(function ($h) use ($resYear, $resMonth, $eventType) {
                return ($h['event_type'] ?? '') === $eventType
                    && (int)($h['resigned_year'] ?? 0) === $resYear
                    && (int)($h['resigned_month'] ?? 0) === $resMonth;
            });

            if (!$alreadyLogged) {
                $this->appendUserPlotingHistory($user, [
                    'event_type'      => $eventType,
                    'resign_category' => $category,
                    'source'          => $source,
                    'from_jabatan'    => $user->jabatan,
                    'to_jabatan'      => $toJabatanLabel,
                    'from_role'       => $user->roles()->first()?->name,
                    'to_role'         => $toRoleLabel,
                    'resigned_year'   => $resYear,
                    'resigned_month'  => $resMonth,
                    'period_label'    => $curLabel,
                    'effective_from'  => $effLabel,
                    'effective_date'  => $effectiveDate,
                    'schedule_id'     => $scheduleId,
                    'notes'           => $reason,
                    'changed_by'      => $changedBy,
                ], false);
            }

            $user->save();

            // Jika sudah efektif non-aktif di bulan berjalan, cabut token aktif seketika
            if ($eliminatedNow) {
                $user->tokens()->delete();
            }
        }

        $norm = $this->normalizeName($user?->name ?: $nama);
        $minKuotaYear = min($resYear, (int)$nowWib->year);
        CutiKuota::where('tahun', '>=', $minKuotaYear)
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
            ->update([
                'is_resigned'    => true,
                'resigned_year'  => $resYear,
                'resigned_month' => $resMonth,
            ]);
    }

    /**
     * Aktifkan kembali naker yang sebelumnya ditandai RESIGN.
     */
    public function reactivateResignedNaker(?User $user, string $nama, ?string $changedBy = null, ?string $layanan = null): void
    {
        if ($user) {
            $oldRes = $user->resignEffectiveLabel();
            $user->resigned_year = null;
            $user->resigned_month = null;
            $user->resigned_at = null;
            $user->resign_reason = null;
            if ($layanan !== null && trim($layanan) !== '') {
                $user->jabatan = trim($layanan);
            }
            $this->appendUserPlotingHistory($user, [
                'event_type'   => 'reactivated',
                'source'       => 'manual_dc',
                'from_jabatan' => $oldRes ? "RESIGN ({$oldRes})" : 'RESIGN',
                'to_jabatan'   => $user->jabatan,
                'notes'        => 'Akun diaktifkan kembali oleh Desk Control.',
                'changed_by'   => $changedBy,
            ], true);
        }

        $norm = $this->normalizeName($user?->name ?: $nama);
        $kuotaUpdate = [
            'is_resigned'    => false,
            'resigned_year'  => null,
            'resigned_month' => null,
        ];
        if ($layanan !== null && trim($layanan) !== '') {
            $kuotaUpdate['layanan'] = trim($layanan);
        }

        CutiKuota::where(function ($q) use ($user, $norm) {
            if ($user) {
                $q->where('user_id', $user->id);
                if ($norm !== '') {
                    $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
                }
            } elseif ($norm !== '') {
                $q->whereRaw('LOWER(TRIM(nama)) = ?', [$norm]);
            }
        })->update($kuotaUpdate);
    }

    public function formatMonthYearLabel(int $year, int $month): string
    {
        $months = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        return ($months[$month] ?? $month) . ' ' . $year;
    }

    public function formatNextMonthLabel(int $year, int $month): string
    {
        $nextYear = $month === 12 ? $year + 1 : $year;
        $nextMonth = $month === 12 ? 1 : $month + 1;
        return $this->formatMonthYearLabel($nextYear, $nextMonth);
    }

    private function calcCompletedMonths(string $joinStr, Carbon $asOf): int
    {
        $diff = Carbon::parse($joinStr)->startOfDay()->diff($asOf);
        return ($diff->y * 12) + $diff->m;
    }

    private function formatTenureLabel(string $joinStr, Carbon $asOf): string
    {
        $diff = Carbon::parse($joinStr)->startOfDay()->diff($asOf);
        if ($diff->y > 0 && $diff->m > 0) {
            return "{$diff->y} thn {$diff->m} bln";
        }
        if ($diff->y > 0) {
            return "{$diff->y} thn";
        }
        if ($diff->m > 0) {
            return "{$diff->m} bln";
        }
        return "{$diff->d} hr";
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $str = strtolower(trim((string)$value));
        return in_array($str, ['1', 'true', 'yes', 'on', 'ya'], true);
    }
}
