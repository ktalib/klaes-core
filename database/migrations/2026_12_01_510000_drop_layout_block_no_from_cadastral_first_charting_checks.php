<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1st Charting Check (user, 2026-12-01): the Block No. added earlier the same day was a dictation slip for the plot
 * number ("if the block number was not there before, remove it"). Dropped only while no entry holds one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('cadastral_first_charting_checks') || ! $s->hasColumn('cadastral_first_charting_checks', 'layout_block_no')) return;
        if (DB::connection('sqlsrv')->table('cadastral_first_charting_checks')->whereNotNull('layout_block_no')->exists()) {
            throw new RuntimeException('Some 1st Charting Check entries hold a Block No.: not dropped.');
        }
        $s->table('cadastral_first_charting_checks', fn (Blueprint $t) => $t->dropColumn('layout_block_no'));
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('cadastral_first_charting_checks') && ! $s->hasColumn('cadastral_first_charting_checks', 'layout_block_no')) {
            $s->table('cadastral_first_charting_checks', fn (Blueprint $t) => $t->string('layout_block_no', 100)->nullable());
        }
    }
};
