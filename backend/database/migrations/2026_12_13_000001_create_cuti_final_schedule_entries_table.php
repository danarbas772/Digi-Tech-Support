<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuti_final_schedules', function (Blueprint $table) {
            $table->string('source_sheet')->nullable()->after('notes');
            $table->unsignedInteger('imported_nakers_count')->default(0)->after('source_sheet');
            $table->unsignedInteger('imported_entries_count')->default(0)->after('imported_nakers_count');
            $table->json('imported_layanans')->nullable()->after('imported_entries_count');
            $table->json('shift_summary')->nullable()->after('imported_layanans');
        });

        Schema::create('cuti_final_schedule_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('final_schedule_id')
                ->constrained('cuti_final_schedules')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedSmallInteger('tahun')->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->unsignedInteger('row_order')->default(0);
            $table->string('nama');
            $table->string('norm_nama')->index();
            $table->string('email_corpo')->nullable();
            $table->string('nip')->nullable();
            $table->string('username_sip')->nullable()->index();
            $table->string('finger_id')->nullable();
            $table->string('gender')->nullable();
            $table->string('level')->nullable();
            $table->string('layanan');
            $table->string('norm_layanan')->index();
            $table->string('team_leader')->nullable();
            $table->json('days');
            $table->json('shift_summary')->nullable();
            $table->unsignedSmallInteger('total_hari_kerja')->default(0);
            $table->unsignedSmallInteger('total_hari')->default(0);
            $table->string('kesesuaian')->nullable();
            $table->timestamps();

            $table->index(['tahun', 'bulan', 'norm_layanan'], 'cfs_entries_period_layanan_idx');
            $table->index(['tahun', 'bulan', 'norm_nama'], 'cfs_entries_period_nama_idx');
            $table->index(['final_schedule_id', 'norm_layanan'], 'cfs_entries_sched_layanan_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cuti_final_schedule_entries');

        Schema::table('cuti_final_schedules', function (Blueprint $table) {
            $table->dropColumn([
                'source_sheet',
                'imported_nakers_count',
                'imported_entries_count',
                'imported_layanans',
                'shift_summary',
            ]);
        });
    }
};
