<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company beacon prefixes as a lookup table (user, 2026-12-04: "the prefix should be drop down and with a lookup table,
 * with field for is_used"). Manual Assign Beacon Prefix picks from it. Seeded with every one- and two-letter prefix
 * (A-Z, AA-ZZ: 702 rows); is_used / used_by are then filled from who holds each one today
 * (SurveyCompanyRegistry::syncPrefixLookup: companies, issued beacon numbers, the Public Beacon Pool, the Beacon Prefix
 * list). Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_company_beacon_prefixes')) {
            $s->create('survey_company_beacon_prefixes', function (Blueprint $t) {
                $t->id();
                $t->string('prefix', 3)->unique();
                $t->unsignedTinyInteger('letters')->default(1);      // 1 or 2 (how many letters)
                $t->boolean('is_used')->default(false);
                $t->string('used_by', 255)->nullable();              // who holds it, e.g. the company's name
                $t->unsignedBigInteger('used_by_company_id')->nullable();
                $t->unsignedInteger('sort_order')->default(0);
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        $db = DB::connection('sqlsrv');
        if ($db->table('survey_company_beacon_prefixes')->exists()) return;
        $now = now();
        $rows = [];
        $order = 0;
        foreach (range('A', 'Z') as $a) $rows[] = ['prefix' => $a, 'letters' => 1, 'sort_order' => ++$order, 'created_at' => $now, 'updated_at' => $now];
        foreach (range('A', 'Z') as $a) foreach (range('A', 'Z') as $b) $rows[] = ['prefix' => $a . $b, 'letters' => 2, 'sort_order' => ++$order, 'created_at' => $now, 'updated_at' => $now];
        foreach (array_chunk($rows, 200) as $chunk) $db->table('survey_company_beacon_prefixes')->insert($chunk);
    }

    public function down(): void
    {
        // Forward only (a lookup the assign tool reads).
    }
};
