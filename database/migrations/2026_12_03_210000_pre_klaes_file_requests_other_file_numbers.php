<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-KLAES File Requests: other file numbers come from the global selector through a "+" (add more), any number
 * of them (user, 2026-12-03). Kept as a JSON list; the single typed other_file_number column is no longer used.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('pre_klaes_file_requests', 'other_file_numbers')) {
            return;
        }
        Schema::connection('sqlsrv')->table('pre_klaes_file_requests', function (Blueprint $t) {
            $t->text('other_file_numbers')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('pre_klaes_file_requests', 'other_file_numbers')) {
            Schema::connection('sqlsrv')->table('pre_klaes_file_requests', function (Blueprint $t) {
                $t->dropColumn('other_file_numbers');
            });
        }
    }
};
