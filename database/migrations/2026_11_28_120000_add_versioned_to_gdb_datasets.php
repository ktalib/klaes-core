<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A feature dataset registered as versioned (Kunle, 2026-11-28: "Register As Versioned is supposed to be on the
 * Feature Dataset"): as ArcGIS, registering the dataset registers every feature class in it, and a class made in it
 * later is registered too. KLAES_GDB only (connection gdb); additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('gdb');
        if ($s->hasTable('gdb_datasets') && ! $s->hasColumn('gdb_datasets', 'versioned')) {
            $s->table('gdb_datasets', function (Blueprint $t) {
                $t->boolean('versioned')->default(false);
                $t->timestamp('registered_at')->nullable();
                $t->string('registered_by_name', 128)->nullable();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('gdb');
        if ($s->hasTable('gdb_datasets') && $s->hasColumn('gdb_datasets', 'versioned')) {
            $s->table('gdb_datasets', function (Blueprint $t) {
                $t->dropColumn(['versioned', 'registered_at', 'registered_by_name']);
            });
        }
    }
};
