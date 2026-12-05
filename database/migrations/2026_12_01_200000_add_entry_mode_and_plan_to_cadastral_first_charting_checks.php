<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1st Charting Check (user, 2026-12-01), additive:
 *  - entry_mode: Composite Plan entries start with "NEW CHECKING" (new) or "CAPTURE EXISTING" (existing);
 *  - design_status: a new checking says whether the plot is "On the Design" (on the Layout Plan) or
 *    "Out of Design" (not on the Layout Sheet / Plan);
 *  - plan_*: the plan of a file with no index record ("don't put validation on the file numbers, especially for
 *    files that have not been indexed"): kept in the file's EDMS folder and pointed at from here, since a scannings
 *    row needs a file_indexing_id. An indexed file's plan goes through cadastral_documents as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $add = fn (string $col) => ! $s->hasColumn('cadastral_first_charting_checks', $col);

        $s->table('cadastral_first_charting_checks', function (Blueprint $t) use ($add) {
            if ($add('entry_mode')) $t->string('entry_mode', 10)->nullable();        // new | existing
            if ($add('design_status')) $t->string('design_status', 10)->nullable();  // on | out
            if ($add('plan_path')) $t->string('plan_path', 500)->nullable();
            if ($add('plan_name')) $t->string('plan_name', 255)->nullable();
            if ($add('plan_mime')) $t->string('plan_mime', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->table('cadastral_first_charting_checks', function (Blueprint $t) {
            $t->dropColumn(['entry_mode', 'design_status', 'plan_path', 'plan_name', 'plan_mime']);
        });
    }
};
