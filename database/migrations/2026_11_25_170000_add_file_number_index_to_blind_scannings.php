<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quick Search / Indexed Files scan check looked up blind_scannings by file_number with no index: a full read of
 * ~1.9M rows (up to ~15 s cold). Built ONLINE so Blind Scan uploads keep writing while it builds. Index only, no data.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::connection('sqlsrv')->selectOne(
            "SELECT 1 AS x FROM sys.indexes WHERE object_id = OBJECT_ID('blind_scannings') AND name = 'IX_blind_scannings_file_number'"
        );
        if (! $exists) {
            DB::connection('sqlsrv')->statement(
                'CREATE NONCLUSTERED INDEX IX_blind_scannings_file_number ON blind_scannings (file_number) INCLUDE (local_pc_path) WITH (ONLINE = ON)'
            );
        }
    }

    public function down(): void
    {
        DB::connection('sqlsrv')->statement(
            "IF EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('blind_scannings') AND name = 'IX_blind_scannings_file_number') DROP INDEX IX_blind_scannings_file_number ON blind_scannings"
        );
    }
};
