<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-KLAES File Requests: one form for every paper sheet (user, 2026-12-03, "no need for requests type,
 * it should be one"). The slip type is no longer captured, so its columns become optional (kept, unused).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::connection('sqlsrv')->hasColumn('pre_klaes_file_requests', 'slip_type')) {
            return;
        }
        DB::connection('sqlsrv')->statement('ALTER TABLE pre_klaes_file_requests ALTER COLUMN slip_type NVARCHAR(60) NULL');
    }

    public function down(): void
    {
        // Left nullable: rows captured without a slip type would block NOT NULL.
    }
};
