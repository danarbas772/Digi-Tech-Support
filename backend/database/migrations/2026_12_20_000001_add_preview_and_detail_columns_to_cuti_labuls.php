<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuti_labuls', function (Blueprint $table) {
            $table->string('site', 80)->nullable()->after('layanan');
            $table->longText('sheets_data')->nullable()->after('source_sheet');
            $table->longText('research_summary')->nullable()->after('sheets_data');
        });

        Schema::table('cuti_labul_entries', function (Blueprint $table) {
            $table->string('site', 80)->nullable()->after('layanan');
            $table->string('gender', 30)->nullable()->after('site');
            $table->string('level', 60)->nullable()->after('gender');
            $table->unsignedSmallInteger('total_hari_kerja')->default(0)->after('level');
            $table->unsignedSmallInteger('sk_days')->default(0)->after('total_hari_kerja');
            $table->unsignedSmallInteger('iz_days')->default(0)->after('sk_days');
            $table->unsignedSmallInteger('ik_days')->default(0)->after('iz_days');
            $table->unsignedSmallInteger('al_days')->default(0)->after('ik_days');
            $table->unsignedSmallInteger('cuti_days')->default(0)->after('al_days');
            $table->unsignedSmallInteger('ctsk_days')->default(0)->after('cuti_days');
            $table->unsignedSmallInteger('ctd_days')->default(0)->after('ctsk_days');
            $table->unsignedSmallInteger('rsgn_days')->default(0)->after('ctd_days');
            $table->unsignedSmallInteger('tr_days')->default(0)->after('rsgn_days');
            $table->unsignedSmallInteger('total_tidak_masuk_tanpa_cuti')->default(0)->after('tr_days');
            $table->unsignedSmallInteger('total_masuk_tanpa_cuti')->default(0)->after('total_tidak_masuk_tanpa_cuti');
            $table->unsignedSmallInteger('total_tidak_masuk_dengan_cuti')->default(0)->after('total_masuk_tanpa_cuti');
            $table->unsignedSmallInteger('total_masuk_dengan_cuti')->default(0)->after('total_tidak_masuk_dengan_cuti');
            $table->unsignedSmallInteger('jumlah_telat')->default(0)->after('total_masuk_dengan_cuti');
            $table->unsignedSmallInteger('total_ketepatan_hadir')->default(0)->after('jumlah_telat');
            $table->decimal('kehadiran_dengan_cuti_pct', 5, 2)->default(100.00)->after('kehadiran_pct');
            $table->text('catatan')->nullable()->change();
            $table->text('ket_telat')->nullable()->after('catatan');
            $table->text('ket_sakit_ctd')->nullable()->after('ket_telat');
            $table->longText('daily_shifts')->nullable()->after('ket_sakit_ctd');
        });
    }

    public function down(): void
    {
        Schema::table('cuti_labul_entries', function (Blueprint $table) {
            $table->dropColumn([
                'site',
                'gender',
                'level',
                'total_hari_kerja',
                'sk_days',
                'iz_days',
                'ik_days',
                'al_days',
                'cuti_days',
                'ctsk_days',
                'ctd_days',
                'rsgn_days',
                'tr_days',
                'total_tidak_masuk_tanpa_cuti',
                'total_masuk_tanpa_cuti',
                'total_tidak_masuk_dengan_cuti',
                'total_masuk_dengan_cuti',
                'jumlah_telat',
                'total_ketepatan_hadir',
                'kehadiran_dengan_cuti_pct',
                'ket_telat',
                'ket_sakit_ctd',
                'daily_shifts',
            ]);
        });

        Schema::table('cuti_labuls', function (Blueprint $table) {
            $table->dropColumn(['site', 'sheets_data', 'research_summary']);
        });
    }
};
