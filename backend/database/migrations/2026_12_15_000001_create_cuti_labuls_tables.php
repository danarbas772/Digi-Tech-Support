<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuti_labuls', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->unsignedSmallInteger('tahun')->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->string('layanan')->nullable();
            $table->string('source_type', 20)->default('FILE');
            $table->string('original_filename')->nullable();
            $table->string('file_path')->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->text('notes')->nullable();
            $table->string('source_sheet')->nullable();
            $table->unsignedInteger('imported_nakers_count')->default(0);
            $table->unsignedInteger('below_hundred_count')->default(0);
            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['tahun', 'bulan'], 'cuti_labuls_period_idx');
        });

        Schema::create('cuti_labul_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('labul_id')
                ->constrained('cuti_labuls')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('kuota_id')
                ->nullable()
                ->constrained('cuti_kuotas')
                ->nullOnDelete();
            $table->unsignedSmallInteger('tahun')->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->string('nama');
            $table->string('norm_nama')->index();
            $table->string('username_sip')->nullable();
            $table->string('layanan')->nullable();
            $table->decimal('kehadiran_pct', 5, 2)->default(100.00);
            $table->decimal('ketepatan_hadir_pct', 5, 2)->default(100.00);
            $table->unsignedInteger('total_late_minutes')->default(0);
            $table->string('catatan')->nullable();
            $table->timestamps();

            $table->index(['tahun', 'bulan', 'norm_nama'], 'cuti_labul_entries_period_nama_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cuti_labul_entries');
        Schema::dropIfExists('cuti_labuls');
    }
};
