<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * e-Charting: the UTM sheet replaces the Plan (Kunle, recording 148, 2026-11-29: "parcel fabric uses plan ID ...
 * everywhere we have plan, change it to sheet ID"; user 2026-11-29: the sheet is one of the 696 UTM sheets, and the
 * plan's Surveyor / Company / Survey Date / Legal Date move onto the plot).
 *  - every e-Charting layer's Plan table is soft-deleted (its plans were tests, deleted 2026-11-29);
 *  - the plot's PlanID key goes (field + Configurable Entries row); SheetID (metric_sheets.id) stays the plot's key;
 *  - the plot gets Company, Survey Date and Legal Date after Surveyed By (the plot's existing "Surveyed By" is the
 *    plan's Surveyor), as Configurable Entries rows and on every e-Charting Polygon;
 *  - the Plan's default fields (Configurable Entries › e-Charting › Plan) are deleted.
 * survey_layer_features.rel_plan_id stays (additive only). Everything touched is written to storage/app/backups first.
 */
return new class extends Migration
{
    private const ADD = [
        ['name' => 'Company', 'alias' => 'Company', 'type' => 'text', 'length' => 150],
        ['name' => 'SurveyDate', 'alias' => 'Survey Date', 'type' => 'date', 'length' => null],
        ['name' => 'LegalDate', 'alias' => 'Legal Date', 'type' => 'date', 'length' => null],
    ];

    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        $db = DB::connection('sqlsrv');
        if (! $s->hasTable('survey_plotting_fields') || ! $s->hasColumn('survey_plotting_fields', 'kind') || ! $s->hasColumn('survey_feature_layers', 'plotting_role')) return;

        $charting = $db->table('survey_feature_layers')->where('geometry_type', 'charting')->pluck('id');
        $parts = $db->table('survey_feature_layers')->whereIn('parent_id', $charting)->get(['id', 'parent_id', 'plotting_role', 'fields', 'deleted_at']);
        @mkdir(storage_path('app/backups'), 0775, true);
        file_put_contents(storage_path('app/backups/echarting_sheet_replaces_plan_' . now()->format('Ymd_His') . '.json'), json_encode([
            'plotting_fields' => $db->table('survey_plotting_fields')->where('kind', 'charting')->whereIn('role', ['plan', 'polygon'])->get(),
            'parts' => $parts,
        ], JSON_PRETTY_PRINT));

        $db->transaction(function () use ($db, $parts) {
            // Configurable Entries: no Plan; no PlanID on the plot; Company / Survey Date / Legal Date after Surveyed By.
            $db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'plan')->delete();
            $db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'polygon')->where('name', 'PlanID')->delete();
            $have = $db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'polygon')->pluck('name')->map(fn ($n) => strtolower($n))->all();
            $after = (int) ($db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'polygon')->where('name', 'SurveyedBy')->value('sort')
                ?? $db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'polygon')->max('sort'));
            $new = array_values(array_filter(self::ADD, fn ($f) => ! in_array(strtolower($f['name']), $have, true)));
            if ($new) {
                $db->table('survey_plotting_fields')->where('kind', 'charting')->where('role', 'polygon')->where('sort', '>', $after)->increment('sort', count($new));
                foreach ($new as $i => $f) {
                    $db->table('survey_plotting_fields')->insert(['kind' => 'charting', 'role' => 'polygon', 'name' => $f['name'], 'alias' => $f['alias'], 'type' => $f['type'],
                        'length' => $f['length'], 'default_value' => null, 'is_fixed' => false, 'is_active' => true, 'sort' => $after + 1 + $i, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            foreach ($parts as $p) {
                if ($p->plotting_role === 'plan') {
                    if (! $p->deleted_at) $db->table('survey_feature_layers')->where('id', $p->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
                    continue;
                }
                if ($p->plotting_role !== 'polygon') continue;
                $fields = array_values(array_filter((array) json_decode((string) $p->fields, true), fn ($f) => ($f['name'] ?? null) !== 'PlanID'));
                $names = array_map(fn ($f) => strtolower($f['name'] ?? ''), $fields);
                $add = array_map(fn ($f) => $f + ['domain' => null], array_values(array_filter(self::ADD, fn ($f) => ! in_array(strtolower($f['name']), $names, true))));
                if ($add) {
                    $at = array_search('surveyedby', $names, true);
                    array_splice($fields, $at === false ? count($fields) : $at + 1, 0, $add);
                }
                $db->table('survey_feature_layers')->where('id', $p->id)->update(['fields' => json_encode($fields), 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Restore from the backup file written by up() (the Plan tables, PlanID and the Plan's default fields).
    }
};
