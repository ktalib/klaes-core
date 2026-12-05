<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pre-KLAES File Requests gets its own module (user, 2026-12-03: "add the user role now"), as Quick Search - User
 * (#10152): any department, level Lowest, user type ALL. Inserted once; never touches another row.
 */
return new class extends Migration
{
    private const NAME = 'Pre-KLAES File Requests';

    public function up(): void
    {
        $db = DB::connection('sqlsrv');
        if ($db->table('user_roles')->where('name', self::NAME)->exists()) {
            return;
        }
        $now = now();
        $db->table('user_roles')->insert([
            'name' => self::NAME,
            'guard_name' => 'web',
            'description' => 'File Tracking: Pre-KLAES File Requests (capture paper file requests made before KLAES)',
            'department_id' => null,
            'level' => 'Lowest',
            'user_type' => 'ALL',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::connection('sqlsrv')->table('user_roles')->where('name', self::NAME)->delete();
    }
};
