<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $schema = \Illuminate\Support\Facades\Schema::connection('sqlsrv');
        if (! $schema->hasTable('survey_feature_layers')) return;

        $db = DB::connection('sqlsrv');
        foreach ($db->table('survey_feature_layers')->where('plotting_role', 'lines')->whereNull('deleted_at')->get(['id', 'fields']) as $row) {
            $fields = json_decode((string) $row->fields, true);
            if (! is_array($fields)) $fields = [];
            $byName = [];
            foreach ($fields as $field) {
                if (! empty($field['name'])) $byName[$field['name']] = $field;
            }
            foreach ([
                ['from_x', 'From X (Easting)', 'decimal', 18],
                ['from_y', 'From Y (Northing)', 'decimal', 18],
                ['from_z', 'From Z (Height)', 'decimal', 18],
                ['to_x', 'To X (Easting)', 'decimal', 18],
                ['to_y', 'To Y (Northing)', 'decimal', 18],
                ['to_z', 'To Z (Height)', 'decimal', 18],
            ] as [$name, $alias, $type, $length]) {
                if (! isset($byName[$name])) $fields[] = compact('name', 'alias', 'type', 'length');
            }
            $db->table('survey_feature_layers')->where('id', $row->id)->update(['fields' => json_encode(array_values($fields), JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        // The fields remain: these are user-visible layer additions, not safe to remove automatically.
    }
};
