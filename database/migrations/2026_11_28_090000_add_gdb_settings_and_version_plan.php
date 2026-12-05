<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase (user 2026-11-27: who may create versions is set in Configurable Entries): gdb_settings holds the
 * Versions setting (App\Services\Survey\Gdb\VersionPolicy), and a version made under "One version per survey plan"
 * remembers its plan (survey_plan_uploads.id on sqlsrv). Replicas on the KN-MLPP-SG portal (user 2026-11-27: "should have
 * too") belong to a portal account, as portal versions do. Additive, in KLAES_GDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');
        if (! $s->hasTable('gdb_settings')) {
            $s->create('gdb_settings', function (Blueprint $t) {
                $t->string('key', 64)->primary();
                $t->text('value')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamp('updated_at')->nullable();
            });
        }
        if (! $s->hasColumn('gdb_versions', 'survey_plan_upload_id')) {
            $s->table('gdb_versions', function (Blueprint $t) {
                $t->unsignedBigInteger('survey_plan_upload_id')->nullable()->index();
            });
        }
        if (! $s->hasColumn('gdb_replicas', 'owner_portal_account_id')) {
            $s->table('gdb_replicas', function (Blueprint $t) {
                $t->unsignedBigInteger('owner_portal_account_id')->nullable();
                $t->unsignedBigInteger('owner_portal_company_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('gdb');
        if ($s->hasColumn('gdb_replicas', 'owner_portal_account_id')) {
            $s->table('gdb_replicas', fn (Blueprint $t) => $t->dropColumn(['owner_portal_account_id', 'owner_portal_company_id']));
        }
        if ($s->hasColumn('gdb_versions', 'survey_plan_upload_id')) {
            $s->table('gdb_versions', function (Blueprint $t) {
                $t->dropIndex(['survey_plan_upload_id']);
                $t->dropColumn('survey_plan_upload_id');
            });
        }
        $s->dropIfExists('gdb_settings');
    }
};
