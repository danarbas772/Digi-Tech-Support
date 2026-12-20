<?php

use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiLabulEntry;
use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $ruleService = app(CutiRuleService::class);

        // 1. Normalisasi kolom gender di tabel users, labul entries, dan final schedule entries -> PRIA / WANITA
        foreach (User::whereNotNull('gender')->get() as $u) {
            $norm = $ruleService->normalizeGender($u->gender);
            if ($u->gender !== $norm) {
                $u->gender = $norm;
                $u->save();
            }
        }

        foreach (CutiLabulEntry::whereNotNull('gender')->get() as $le) {
            $norm = $ruleService->normalizeGender($le->gender);
            if ($le->gender !== $norm) {
                $le->gender = $norm;
                $le->save();
            }
        }

        foreach (CutiFinalScheduleEntry::whereNotNull('gender')->get() as $se) {
            $norm = $ruleService->normalizeGender($se->gender);
            if ($se->gender !== $norm) {
                $se->gender = $norm;
                $se->save();
            }
        }

        // 2. Bangun peta gender terbaru dari users, labul, dan final schedule untuk melengkapi cuti_kuotas
        $genderByUserId = User::whereNotNull('gender')->pluck('gender', 'id')->all();
        $genderByNorm = [];

        foreach (CutiFinalScheduleEntry::whereNotNull('gender')->orderByDesc('tahun')->orderByDesc('bulan')->get(['norm_nama', 'gender']) as $se) {
            $kn = trim((string)$se->norm_nama);
            if ($kn !== '' && !isset($genderByNorm[$kn])) {
                $genderByNorm[$kn] = $se->gender;
            }
        }
        foreach (CutiLabulEntry::whereNotNull('gender')->orderByDesc('tahun')->orderByDesc('bulan')->get(['norm_nama', 'nama', 'gender']) as $le) {
            $kn = trim((string)$le->norm_nama) ?: $ruleService->normalizeName((string)$le->nama);
            if ($kn !== '' && !isset($genderByNorm[$kn])) {
                $genderByNorm[$kn] = $le->gender;
            }
        }
        foreach (User::whereNotNull('gender')->get(['name', 'gender']) as $u) {
            $kn = $ruleService->normalizeName($u->name);
            if ($kn !== '') {
                $genderByNorm[$kn] = $u->gender;
            }
        }

        // 3. Normalisasi & lengkapi gender pada cuti_kuotas
        foreach (CutiKuota::all() as $k) {
            $normVal = $ruleService->normalizeGender($k->gender);
            if ($normVal === null && $k->user_id && isset($genderByUserId[$k->user_id])) {
                $normVal = $ruleService->normalizeGender($genderByUserId[$k->user_id]);
            }
            if ($normVal === null) {
                $kn = $ruleService->normalizeName((string)$k->nama);
                if ($kn !== '' && isset($genderByNorm[$kn])) {
                    $normVal = $ruleService->normalizeGender($genderByNorm[$kn]);
                }
            }
            if ($k->gender !== $normVal) {
                $k->gender = $normVal;
                $k->save();
            }
        }
    }

    public function down(): void
    {
        // Normalisasi nilai kanonik PRIA/WANITA aman untuk tetap dipertahankan.
    }
};
