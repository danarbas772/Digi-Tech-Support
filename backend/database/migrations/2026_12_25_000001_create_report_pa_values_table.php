<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('report_pa_values')) {
            return;
        }

        Schema::create('report_pa_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('indicator_code', 64);
            $table->decimal('value_numeric', 12, 4)->nullable();
            $table->string('value_text', 32)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'tahun', 'bulan', 'indicator_code'], 'report_pa_values_unique_idx');
            $table->index(['tahun', 'bulan'], 'report_pa_values_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_pa_values');
    }
};

