<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuti_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('cuti_requests', 'evidence_path')) {
                $table->string('evidence_path', 500)->nullable()->after('alasan');
            }
            if (!Schema::hasColumn('cuti_requests', 'evidence_original_name')) {
                $table->string('evidence_original_name', 255)->nullable()->after('evidence_path');
            }
            if (!Schema::hasColumn('cuti_requests', 'evidence_mime_type')) {
                $table->string('evidence_mime_type', 100)->nullable()->after('evidence_original_name');
            }
            if (!Schema::hasColumn('cuti_requests', 'evidence_size')) {
                $table->unsignedBigInteger('evidence_size')->nullable()->after('evidence_mime_type');
            }
            if (!Schema::hasColumn('cuti_requests', 'evidence_original_size')) {
                $table->unsignedBigInteger('evidence_original_size')->nullable()->after('evidence_size');
            }
            if (!Schema::hasColumn('cuti_requests', 'evidence_compression_engine')) {
                $table->string('evidence_compression_engine', 40)->nullable()->after('evidence_original_size');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cuti_requests', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'evidence_path',
                'evidence_original_name',
                'evidence_mime_type',
                'evidence_size',
                'evidence_original_size',
                'evidence_compression_engine',
            ], fn ($col) => Schema::hasColumn('cuti_requests', $col)));

            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
