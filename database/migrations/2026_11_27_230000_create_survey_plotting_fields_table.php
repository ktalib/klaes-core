<?php

use App\Models\Survey\SurveyFeatureLayer as Layer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Configurable Entries › Plotting Layer Fields (user, 2026-11-27): the fields every plotting layer's Points, Lines and
 * Polygon start with, kept here instead of in the code. is_fixed rows are the fields the plotting fills in (their names and
 * types never change; admins set the alias, length and default); the others are extra default fields (e.g. beacon_type
 * "Reference Beacon") that admins add, change or switch off. Seeded with today's built-in fields.
 * Additive: a new table on sqlsrv.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_plotting_fields')) {
            return;
        }
        $s->create('survey_plotting_fields', function (Blueprint $t) {
            $t->id();
            $t->string('role', 10);                         // points | lines | polygon
            $t->string('name', 30);
            $t->string('alias', 60)->nullable();
            $t->string('type', 10);                         // integer | decimal | text | date | boolean
            $t->unsignedInteger('length')->nullable();
            $t->string('default_value', 400)->nullable();
            $t->boolean('is_fixed')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['role', 'name']);
        });
        $rows = [];
        foreach (Layer::PLOTTING_ROLES as $role => $def) {
            foreach ($def['fields'] as $i => $f) {
                $rows[] = ['role' => $role, 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                    'default_value' => null, 'is_fixed' => true, 'is_active' => true, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (Layer::PLOTTING_EXTRA[$role] ?? [] as $i => $f) {
                $rows[] = ['role' => $role, 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'], 'length' => $f['length'] ?? null,
                    'default_value' => $f['default'] ?? null, 'is_fixed' => false, 'is_active' => true, 'sort' => 100 + $i, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        DB::connection('sqlsrv')->table('survey_plotting_fields')->insert($rows);
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plotting_fields');
    }
};
