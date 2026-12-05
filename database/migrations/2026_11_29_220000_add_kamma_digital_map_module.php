<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * KAMMA › Digital Map in the KLAES sidebar (user, 2026-11-29: "let add to the kamma Digital Map too"): the module
 * "KAMMA - Digital Map" (user_roles), granted in the permission grid; a Super Admin always sees it. It opens the Digital
 * Map in KAMMA mode (?url=kamma), where Create Feature makes a Charting layer as Physical Planning's. KLAES has no KAMMA
 * department, so the module sits under ALL. Additive: one row, added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasTable('user_roles')) return;
        $db = DB::connection('sqlsrv');
        if ($db->table('user_roles')->where('name', 'KAMMA - Digital Map')->exists()) return;
        $db->table('user_roles')->insert([
            'name' => 'KAMMA - Digital Map', 'guard_name' => 'web', 'description' => 'KAMMA - Digital Map: plots drawn with their sides, area and details (Charting layer)',
            'department_id' => 1, 'level' => 'High', 'user_type' => 'Operations', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Left in place: removing a module that has been granted would strand its grants.
    }
};
