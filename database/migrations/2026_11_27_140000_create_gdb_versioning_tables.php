<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase, phase 2: versioning (docs/plans/SURVEY_SDE_VERSIONING_PLAN.md, 2026-11-27), in KLAES_GDB:
 *   gdb_states      the state lineage (create / edit / reconcile / post); a reconcile or create records the version's new base
 *   gdb_edits       the "updates table" (Kunle, Recording 112): every insert / update / delete made in a version; for
 *                   DEFAULT (posts into survey_layer_features) also the feature as it was before, so DEFAULT can be read
 *                   as it stood at any state
 *   gdb_registered  feature layers registered as versioned
 *   gdb_reconciles, gdb_conflicts  each reconcile and the features edited on both sides
 *   gdb_sessions    who is connected to which version (Geodatabase Administration > Connections)
 * Additive: new tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');

        if (! $s->hasTable('gdb_states')) {
            $s->create('gdb_states', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('version_id')->index();
                $t->string('kind', 12);                                   // create | edit | reconcile | post | clear
                $t->unsignedBigInteger('base_state_id')->nullable();      // the version's base from this state on
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('user_name', 128)->nullable();
                $t->string('note', 255)->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }

        if (! $s->hasTable('gdb_edits')) {
            $s->create('gdb_edits', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('version_id');
                $t->unsignedBigInteger('state_id');
                $t->unsignedBigInteger('layer_id');
                $t->string('feature_key', 40);                            // f<base id> | n<edit id> (new in a version)
                $t->string('op', 10);                                     // insert | update | delete | clear
                $t->longText('geometry')->nullable();
                $t->longText('attribute_values')->nullable();
                $t->boolean('before_exists')->nullable();                 // DEFAULT rows: the feature before this change
                $t->longText('before_geometry')->nullable();
                $t->longText('before_values')->nullable();
                $t->string('from_key', 40)->nullable();                   // a post: the version's key it came from
                $t->unsignedBigInteger('survey_plan_upload_id')->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('user_name', 128)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['version_id', 'layer_id', 'state_id']);
                $t->index(['version_id', 'feature_key']);
            });
        }

        if (! $s->hasTable('gdb_registered')) {
            $s->create('gdb_registered', function (Blueprint $t) {
                $t->unsignedBigInteger('layer_id')->primary();
                $t->unsignedBigInteger('registered_by')->nullable();
                $t->string('registered_by_name', 128)->nullable();
                $t->timestamp('registered_at')->useCurrent();
            });
        }

        if (! $s->hasTable('gdb_reconciles')) {
            $s->create('gdb_reconciles', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('version_id')->index();
                $t->unsignedBigInteger('target_id');
                $t->unsignedBigInteger('from_state_id');
                $t->unsignedBigInteger('to_state_id')->nullable();
                $t->string('policy', 10);                                 // target | edit
                $t->unsignedInteger('conflicts')->default(0);
                $t->boolean('aborted')->default(false);
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('user_name', 128)->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }

        if (! $s->hasTable('gdb_conflicts')) {
            $s->create('gdb_conflicts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('reconcile_id')->index();
                $t->unsignedBigInteger('version_id')->index();
                $t->unsignedBigInteger('layer_id');
                $t->string('feature_key', 40);
                $t->string('kind', 20);                                   // update-update | update-delete | delete-update
                $t->longText('edit_json')->nullable();
                $t->longText('target_json')->nullable();
                $t->longText('ancestor_json')->nullable();
                $t->string('resolution', 10)->nullable();                 // edit | target | ancestor
                $t->unsignedBigInteger('resolved_by')->nullable();
                $t->timestamp('resolved_at')->nullable();
            });
        }

        if (! $s->hasTable('gdb_sessions')) {
            $s->create('gdb_sessions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('user_name', 128)->nullable();
                $t->unsignedBigInteger('version_id');
                $t->string('client', 20);                                 // web | desktop
                $t->string('machine', 128)->nullable();
                $t->boolean('editing')->default(false);
                $t->timestamp('last_seen');
                $t->unique(['user_id', 'version_id', 'client']);
            });
        }
    }

    public function down(): void
    {
        foreach (['gdb_sessions', 'gdb_conflicts', 'gdb_reconciles', 'gdb_registered', 'gdb_edits', 'gdb_states'] as $t) {
            Schema::connection('gdb')->dropIfExists($t);
        }
    }
};
