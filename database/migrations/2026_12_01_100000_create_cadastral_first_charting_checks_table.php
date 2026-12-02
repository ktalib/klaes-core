<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1st Charting Check (user, 2026-12-01): a small data entry card for plots already charted,
 * under Direct Allocation, Composite and Conversion. Direct / Composite record the TP No.,
 * Conversion the UTM / Topo sheet; then Layout Name, File No., Land Use, Plot No., File Title.
 * A file number is entered once (filtered unique index on live rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('sqlsrv');
        if ($schema->hasTable('cadastral_first_charting_checks')) return;

        $schema->create('cadastral_first_charting_checks', function (Blueprint $t) {
            $t->id();
            $t->string('check_type', 20)->index();          // direct | composite | conversion
            $t->string('tp_no', 120)->nullable();            // Direct Allocation / Composite
            $t->string('utm_sheet', 255)->nullable();        // Conversion: UTM / Topo sheet
            $t->string('layout_name', 255)->nullable();
            $t->string('file_number', 100);
            $t->unsignedBigInteger('file_indexing_id')->nullable();
            $t->string('land_use', 100)->nullable();
            $t->string('plot_no', 100)->nullable();
            $t->string('file_title', 500)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::connection('sqlsrv')->statement(
            'CREATE UNIQUE INDEX ux_cad_first_charting_checks_file ON cadastral_first_charting_checks (file_number) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('cadastral_first_charting_checks');
    }
};
