<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1st Charting Check (user, 2026-12-01): the plot number as seen on the Layout, typed on the card, beside the plot
 * number backfilled from the records (plot_no). Additive: a nullable column. (A layout_block_no column added with it the
 * same day was a dictation slip; 2026_12_01_510000 drops it, and it is no longer added here.)
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('cadastral_first_charting_checks')) return;

        $s->table('cadastral_first_charting_checks', function (Blueprint $t) use ($s) {
            if (! $s->hasColumn('cadastral_first_charting_checks', 'layout_plot_no')) $t->string('layout_plot_no', 100)->nullable();
        });
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        foreach (['layout_plot_no'] as $c) {
            if ($s->hasColumn('cadastral_first_charting_checks', $c)) $s->table('cadastral_first_charting_checks', fn (Blueprint $t) => $t->dropColumn($c));
        }
    }
};
