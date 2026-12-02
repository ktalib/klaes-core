<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overlap Report (user, 2026-12-01): a plot right-clicked on the e-Charting map asks "Does this plot overlap another
 * plot? Yes / No" and keeps the answer with the overlaps the system found, as an Overlap Report Sheet. A plot saved
 * over another plot opens the report card by itself (source 'auto').
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('sqlsrv');
        if ($schema->hasTable('survey_plot_overlap_reports')) return;

        $schema->create('survey_plot_overlap_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_layer_feature_id')->index();   // the plot
            $t->unsignedBigInteger('survey_feature_layer_id')->nullable();
            $t->string('layer_name', 255)->nullable();
            $t->string('file_number', 100)->nullable()->index();
            $t->string('plot_no', 100)->nullable();
            $t->decimal('area_sqm', 14, 2)->nullable();
            $t->string('answer', 3);                                       // yes | no
            $t->string('source', 10)->default('manual');                  // manual (right-click) | auto (on save)
            $t->unsignedInteger('detected_count')->default(0);            // overlaps the system found
            $t->text('overlaps')->nullable();                             // JSON: the overlaps found when it was made
            $t->text('remarks')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('created_by_name', 255)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plot_overlap_reports');
    }
};
