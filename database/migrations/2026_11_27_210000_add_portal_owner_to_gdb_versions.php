<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase (docs/plans/SURVEY_SDE_VERSIONING_PLAN.md, user 2026-11-27: portal layers "they should have"
 * versioning): a version made on the KN-MLPP-SG portal belongs to a surveyor's portal account, whose ids are not KLAES
 * user ids. owner_user_id stays null for those; the account and its company say who owns it and who may see it.
 * Additive: two nullable columns on gdb_versions, in KLAES_GDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');
        if (! $s->hasColumn('gdb_versions', 'owner_portal_account_id')) {
            $s->table('gdb_versions', function (Blueprint $t) {
                $t->unsignedBigInteger('owner_portal_account_id')->nullable();
                $t->unsignedBigInteger('owner_portal_company_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('gdb');
        if ($s->hasColumn('gdb_versions', 'owner_portal_account_id')) {
            $s->table('gdb_versions', fn (Blueprint $t) => $t->dropColumn(['owner_portal_account_id', 'owner_portal_company_id']));
        }
    }
};
