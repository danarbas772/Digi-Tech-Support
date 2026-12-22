<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_import_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tahun')->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->string('period_label', 60);
            $table->string('title', 255);
            $table->string('original_filename', 255)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('status', 30)->default('active')->index(); // active | rolled_back
            $table->unsignedInteger('total_count')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('mutated_count')->default(0);
            $table->unsignedInteger('resigned_count')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploader_name', 255)->nullable();
            $table->foreignId('rolled_back_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rolled_back_by_name', 255)->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->text('rollback_reason')->nullable();
            $table->json('rollback_summary')->nullable();
            $table->timestamps();

            $table->index(['tahun', 'bulan', 'status']);
        });

        Schema::create('user_import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('user_import_batches')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action_type', 30)->index(); // inserted | mutated | updated | resigned | unchanged
            $table->string('user_name', 255);
            $table->string('user_email', 255);
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->json('changes')->nullable();
            $table->string('rollback_status', 45)->nullable();
            $table->string('rollback_note', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'batch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_import_items');
        Schema::dropIfExists('user_import_batches');
    }
};
