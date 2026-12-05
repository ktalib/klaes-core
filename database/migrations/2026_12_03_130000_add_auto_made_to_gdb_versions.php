<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase (Change Request 02122026 item 11, user 2026-12-03): KLAES makes each map user's version itself,
 * a staff user with a map role or a portal surveyor, instead of a Super Admin in the Data Catalog. auto_made_at marks
 * those versions: when the person loses the map role the version and its edits stay, but they can no longer use it.
 * Additive: one nullable column on gdb_versions, in KLAES_GDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');
        if (! $s->hasColumn('gdb_versions', 'auto_made_at')) {
            $s->table('gdb_versions', fn (Blueprint $t) => $t->dateTime('auto_made_at')->nullable());
        }
    }

    public function down(): void
    {
        $s = Schema::connection('gdb');
        if ($s->hasColumn('gdb_versions', 'auto_made_at')) {
            $s->table('gdb_versions', fn (Blueprint $t) => $t->dropColumn('auto_made_at'));
        }
    }
};
