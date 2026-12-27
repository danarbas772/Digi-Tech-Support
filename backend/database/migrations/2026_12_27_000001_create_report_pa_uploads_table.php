<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('report_pa_uploads')) {
            return;
        }

        Schema::create('report_pa_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('slot_key', 32);
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('original_filename');
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('status', 24)->default('completed');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('unmatched_count')->default(0);
            $table->unsignedInteger('saved_values_count')->default(0);
            $table->json('summary_json')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tahun', 'bulan', 'slot_key'], 'report_pa_uploads_period_slot_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_pa_uploads');
    }
};
