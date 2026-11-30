<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * File Movement External destinations (user, 2026-11-26): KAMMA (KNUPDA), KADCA (KNUPDA) departments / units
 * and the other Kano MDAs are offices rows flagged is_external, so File Movement can send to them while
 * Create File Tracker, user office mapping and other office lists leave them out.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('offices', 'is_external')) {
            return;
        }
        Schema::connection('sqlsrv')->table('offices', function (Blueprint $table) {
            $table->boolean('is_external')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('offices', 'is_external')) {
            Schema::connection('sqlsrv')->table('offices', function (Blueprint $table) {
                $table->dropColumn('is_external');
            });
        }
    }
};
