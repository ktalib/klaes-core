<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * KADCA › Digital Map in the KLAES sidebar (user, 2026-11-29: "for KADCA, lets give the sidebar as Digital Map for now"):
 * the module "KADCA - Digital Map" (user_roles), granted in the permission grid like any other; a Super Admin always
 * sees it. It opens the Digital Map in KADCA mode (?url=kadca), where Create Feature makes a Building layer (KADCA).
 * KLAES has no KADCA department, so the module sits under ALL. Additive: one row, added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('sqlsrv')->hasTable('user_roles')) return;
        $db = DB::connection('sqlsrv');
        if ($db->table('user_roles')->where('name', 'KADCA - Digital Map')->exists()) return;
        $db->table('user_roles')->insert([
            'name' => 'KADCA - Digital Map', 'guard_name' => 'web', 'description' => 'KADCA - Digital Map: building outlines inside the plots (Building layer)',
            'department_id' => 1, 'level' => 'High', 'user_type' => 'Operations', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Left in place: removing a module that has been granted would strand its grants.
    }
};
