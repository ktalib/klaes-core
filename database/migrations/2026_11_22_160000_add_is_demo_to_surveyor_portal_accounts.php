<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demo logins on the MLPP-SG portal (user, 2026-11-22): an account marked is_demo signs in on its password alone,
 * with no sign-in code and no security questions. Only set by hand on demo accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasColumn('surveyor_portal_accounts', 'is_demo')) {
            Schema::connection('sqlsrv')->table('surveyor_portal_accounts', fn (Blueprint $t) => $t->boolean('is_demo')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::connection('sqlsrv')->hasColumn('surveyor_portal_accounts', 'is_demo')) {
            Schema::connection('sqlsrv')->table('surveyor_portal_accounts', fn (Blueprint $t) => $t->dropColumn('is_demo'));
        }
    }
};
