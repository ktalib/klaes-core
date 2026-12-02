<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overlap Report Sheet snapshot (user, 2026-12-01: "Plus a snapshot of the intercalation", at the bottom). The report
 * keeps the shape of the plot being charted as it was when the report was made; the overlapped plots' shapes stay in
 * the overlaps JSON. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_plot_overlap_reports') || $s->hasColumn('survey_plot_overlap_reports', 'plot_geometry')) return;

        $s->table('survey_plot_overlap_reports', function (Blueprint $t) {
            $t->longText('plot_geometry')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->table('survey_plot_overlap_reports', function (Blueprint $t) {
            $t->dropColumn('plot_geometry');
        });
    }
};
