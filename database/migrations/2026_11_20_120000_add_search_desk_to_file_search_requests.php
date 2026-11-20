<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which monitor a File Request was sent to: SCB (registry / Pool Office) or ARCHIVE
 * (Digital Archive). Set once, when the request is raised, from the file number's
 * zone in config/file_ranges.php. Nullable on purpose: every request raised before
 * the split stays NULL, which reads as SCB, so the open ones stay with the SCB
 * Monitor (user, 2026-11-20).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('file_search_requests', 'search_desk')) {
            Schema::connection('sqlsrv')->table('file_search_requests', function (Blueprint $table) {
                $table->string('search_desk', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('file_search_requests', 'search_desk')) {
            Schema::connection('sqlsrv')->table('file_search_requests', function (Blueprint $table) {
                $table->dropColumn('search_desk');
            });
        }
    }
};
