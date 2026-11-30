<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Survey geodatabase, phase 1 (docs/plans/SURVEY_SDE_VERSIONING_PLAN.md, 2026-11-27), in the KLAES_GDB database
 * (connection 'gdb'):
 *   gdb_connections: Add Database Connection, saved per user (password encrypted by the app).
 *   gdb_versions:    the version tree; DEFAULT only until phase 2 (states, edits, reconcile, post).
 * Additive: new tables in an empty database.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('gdb');

        if (! $schema->hasTable('gdb_connections')) {
            $schema->create('gdb_connections', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('name', 120);
                $t->string('platform', 30)->default('sqlserver');
                $t->string('instance', 255);
                $t->string('database_name', 128);
                $t->string('auth', 20)->default('database');   // database | klaes (the KLAES server's own login)
                $t->string('username', 128)->nullable();
                $t->text('password_enc')->nullable();            // Crypt::encryptString; null when not saved
                $t->boolean('save_credentials')->default(true);
                $t->string('kind', 20)->nullable();              // esri_sde | sql_spatial (found on connect)
                $t->string('version_name', 128)->default('DEFAULT');
                $t->timestamp('last_connected_at')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }

        if (! $schema->hasTable('gdb_versions')) {
            $schema->create('gdb_versions', function (Blueprint $t) {
                $t->id();
                $t->string('name', 64);
                $t->unsignedBigInteger('owner_user_id')->nullable()->index();
                $t->string('owner_name', 128);
                $t->unsignedBigInteger('parent_id')->nullable()->index();
                $t->string('access', 12)->default('private');    // private | protected | public
                $t->string('description', 255)->nullable();
                $t->unsignedBigInteger('base_state_id')->default(0);
                $t->unsignedBigInteger('state_id')->default(0);
                $t->boolean('is_locked')->default(false);
                $t->timestamps();
                $t->softDeletes();
                $t->unique(['owner_name', 'name']);
            });

            DB::connection('gdb')->table('gdb_versions')->insert([
                'name' => 'DEFAULT', 'owner_user_id' => null, 'owner_name' => 'KLAES', 'parent_id' => null,
                'access' => 'protected', 'description' => 'Instance default version.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('gdb')->dropIfExists('gdb_versions');
        Schema::connection('gdb')->dropIfExists('gdb_connections');
    }
};
