<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase: the gaps left in phases 1-2 and phase 4 (docs/plans/SURVEY_SDE_VERSIONING_PLAN.md, 2026-11-27),
 * in KLAES_GDB:
 *   gdb_layer_settings     Manage > Enable Editor Tracking, per feature class
 *   gdb_privileges         Manage > Privileges: who may select / insert / update / delete in a feature class
 *   gdb_historical_markers Historical versions: a named moment of DEFAULT
 *   gdb_datasets           New > Feature Dataset made in a KLAES server geodatabase before it holds any class
 *   gdb_replicas           Replication: a version checked out to a computer (.gdb) and synchronised back
 * Additive: new tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');

        if (! $s->hasTable('gdb_layer_settings')) {
            $s->create('gdb_layer_settings', function (Blueprint $t) {
                $t->unsignedBigInteger('layer_id')->primary();
                $t->boolean('editor_tracking')->default(false);
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamp('updated_at')->nullable();
            });
        }

        if (! $s->hasTable('gdb_privileges')) {
            $s->create('gdb_privileges', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('layer_id')->index();
                $t->unsignedBigInteger('user_id');
                $t->string('user_name', 128)->nullable();
                $t->boolean('can_select')->default(true);
                $t->boolean('can_insert')->default(false);
                $t->boolean('can_update')->default(false);
                $t->boolean('can_delete')->default(false);
                $t->unsignedBigInteger('granted_by')->nullable();
                $t->timestamp('granted_at')->nullable();
                $t->unique(['layer_id', 'user_id']);
            });
        }

        if (! $s->hasTable('gdb_historical_markers')) {
            $s->create('gdb_historical_markers', function (Blueprint $t) {
                $t->id();
                $t->string('name', 64)->unique();
                $t->string('description', 255)->nullable();
                $t->unsignedBigInteger('state_id');                       // DEFAULT as at this state
                $t->timestamp('moment');
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name', 128)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (! $s->hasTable('gdb_datasets')) {
            $s->create('gdb_datasets', function (Blueprint $t) {
                $t->id();
                $t->string('geodatabase', 60);
                $t->string('name', 60);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->string('created_by_name', 128)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->unique(['geodatabase', 'name']);
            });
        }

        if (! $s->hasTable('gdb_replicas')) {
            $s->create('gdb_replicas', function (Blueprint $t) {
                $t->id();
                $t->string('name', 64);
                $t->unsignedBigInteger('version_id');                     // the replica's own version (child of parent_version_id)
                $t->unsignedBigInteger('parent_version_id');
                $t->text('layer_ids');                                    // JSON: the feature classes checked out
                $t->unsignedInteger('epsg');                              // the .gdb's coordinate system
                $t->unsignedBigInteger('checkout_state_id');              // the replica's version as last sent to the computer
                $t->string('status', 12)->default('out');                 // out | unregistered
                $t->unsignedBigInteger('owner_user_id')->nullable()->index();
                $t->string('owner_name', 128)->nullable();
                $t->string('client', 20)->default('web');                 // web | desktop
                $t->timestamp('last_sync_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['gdb_replicas', 'gdb_datasets', 'gdb_historical_markers', 'gdb_privileges', 'gdb_layer_settings'] as $t) {
            Schema::connection('gdb')->dropIfExists($t);
        }
    }
};
