<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1st Charting Check (user, 2026-12-01): "Once the user selects out of design - then the validations shld be dropped &
 * the user can save the form without all those details. Out of Design means it is not on the Sheet."
 * An Out of Design entry may have no file number, so file_number takes NULL, and "a file is entered once" (the
 * filtered unique index) applies only to entries that carry a file number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasTable('cadastral_first_charting_checks')) return;
        $db = DB::connection('sqlsrv');

        $db->statement("IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'ux_cad_first_charting_checks_file' AND object_id = OBJECT_ID('cadastral_first_charting_checks'))
            DROP INDEX ux_cad_first_charting_checks_file ON cadastral_first_charting_checks");
        $db->statement('ALTER TABLE cadastral_first_charting_checks ALTER COLUMN file_number nvarchar(100) NULL');
        $db->statement('CREATE UNIQUE INDEX ux_cad_first_charting_checks_file ON cadastral_first_charting_checks (file_number)
            WHERE deleted_at IS NULL AND file_number IS NOT NULL');
    }

    public function down(): void
    {
        if (! Schema::connection('sqlsrv')->hasTable('cadastral_first_charting_checks')) return;
        $db = DB::connection('sqlsrv');

        // Only possible while no entry is without a file number.
        $db->statement('DROP INDEX ux_cad_first_charting_checks_file ON cadastral_first_charting_checks');
        $db->statement('ALTER TABLE cadastral_first_charting_checks ALTER COLUMN file_number nvarchar(100) NOT NULL');
        $db->statement('CREATE UNIQUE INDEX ux_cad_first_charting_checks_file ON cadastral_first_charting_checks (file_number) WHERE deleted_at IS NULL');
    }
};
