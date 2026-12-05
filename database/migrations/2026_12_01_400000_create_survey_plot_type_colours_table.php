<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable Entries > Survey > Plot Colours by Application Type (user, 2026-12-01: "there should be settings for
 * this in the configurable entries so that it will be dynamic"). The survey maps colour a plot by its file number:
 * the first active rule (by sort_order) whose prefix the number starts with, or contains, gives the colour; any other
 * plot keeps its layer's colour. Additive: a new table, seeded with the colours the maps used until now (CR item 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('sqlsrv');
        if ($schema->hasTable('survey_plot_type_colours')) return;

        $schema->create('survey_plot_type_colours', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('name', 100);
            $t->string('match', 10)->default('starts');   // starts | contains
            $t->string('patterns', 255);                  // comma separated, upper case: RES-,COM-,IND-,AG-
            $t->string('colour', 7);                      // #rrggbb
            $t->integer('sort_order')->default(100);
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique('name', 'ux_survey_plot_type_colours_name');
        });

        // Recertification first: CON-RES-RC-… is a recertified conversion.
        $rows = [
            ['Recertification', 'contains', '-RC-', '#d97706', 10],
            ['SLTR', 'starts', 'SLTR', '#16a34a', 20],
            ['Conversion', 'starts', 'CON-', '#111827', 30],
            ['Sectional Titling', 'starts', 'ST-', '#9333ea', 40],
            ['Direct Allocation', 'starts', 'RES-,COM-,IND-,AG-', '#2563eb', 50],
        ];
        foreach ($rows as [$name, $match, $patterns, $colour, $order]) {
            DB::connection('sqlsrv')->table('survey_plot_type_colours')->insert([
                'name' => $name, 'match' => $match, 'patterns' => $patterns, 'colour' => $colour, 'sort_order' => $order,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plot_type_colours');
    }
};
