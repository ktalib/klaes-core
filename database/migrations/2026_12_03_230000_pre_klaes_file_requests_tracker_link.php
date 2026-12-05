<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-KLAES File Requests go into File Tracker (user, 2026-12-03): each record's log entry lives in one
 * file_tracker row's movement_log. These columns say which row and which entry, and whether the row was
 * made for the record (the file had no tracker), so an edit or delete finds and undoes exactly that.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('pre_klaes_file_requests', 'file_tracker_id')) {
            return;
        }
        Schema::connection('sqlsrv')->table('pre_klaes_file_requests', function (Blueprint $t) {
            $t->unsignedBigInteger('file_tracker_id')->nullable();
            $t->string('tracker_log_id', 60)->nullable();
            $t->boolean('tracker_created')->default(false);
            $t->index('file_tracker_id');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->table('pre_klaes_file_requests', function (Blueprint $t) {
            $t->dropIndex(['file_tracker_id']);
            $t->dropColumn(['file_tracker_id', 'tracker_log_id', 'tracker_created']);
        });
    }
};
