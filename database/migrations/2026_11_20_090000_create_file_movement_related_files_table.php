<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Related files added on Mail/File Movement (user, 2026-11-20): when a file going in a movement was never
 * recorded as related, the officer adds it there (global file number selector). It is kept here, its own
 * table, and offered as a related file from then on, both ways. A file that is not indexed carries the
 * title the officer entered. New table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('file_movement_related_files')) {
            return;
        }
        Schema::connection('sqlsrv')->create('file_movement_related_files', function (Blueprint $t) {
            $t->id();
            $t->string('file_number', 150)->index();
            $t->string('related_file_number', 150)->index();
            $t->string('related_file_title', 255)->nullable();
            $t->boolean('related_indexed')->default(false);
            $t->string('office_code', 50)->nullable();
            $t->unsignedBigInteger('added_by')->nullable();
            $t->string('added_by_name', 255)->nullable();
            $t->boolean('is_deleted')->default(false);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('file_movement_related_files');
    }
};
