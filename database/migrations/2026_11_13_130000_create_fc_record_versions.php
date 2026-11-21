<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared Record State Versions storage (Kunle, 2026-11-13). It first covered the FC
 * edit modal; other editable registers can use distinct entity keys in the same
 * table. Indexed Files reads its history from file_snapshots.
 *
 * One row per version. Version 1 is the record before its first edit; each later
 * version is the record after an edit. `entity` scopes the source record type so
 * numeric IDs can safely overlap between tables and registers.
 *
 * Run with --path only:
 *   php artisan migrate --path=database/migrations/2026_11_13_130000_create_fc_record_versions.php
 *
 * Additive and guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');

        if (! $s->hasTable('fc_record_versions')) {
            $s->create('fc_record_versions', function (Blueprint $t) {
                $t->id();
                $t->string('entity', 20);
                $t->unsignedBigInteger('record_id');
                $t->string('file_number', 255)->nullable();
                $t->unsignedInteger('version');
                // The source record's fields at this version, as its register shows them.
                $t->text('state');
                // Field keys this version changed against the one before (null on version 1).
                $t->text('changed_fields')->nullable();
                $t->unsignedBigInteger('edited_by')->nullable();
                $t->string('edited_by_name', 255)->nullable();
                $t->dateTime('created_at')->nullable();

                $t->unique(['entity', 'record_id', 'version'], 'fc_record_versions_record_version_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('fc_record_versions');
    }
};
