<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Domain Properties as in ArcGIS (Kunle's sample via the user, 2026-11-23): Field Type, Split policy and Merge policy.
 * Domain Type is always Coded Values. The coded values (survey_feature_domains.coded_values) become
 * [{code, description}] rows. Additive: new columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_feature_domains')) return;
        $s->table('survey_feature_domains', function (Blueprint $t) use ($s) {
            if (! $s->hasColumn('survey_feature_domains', 'field_type')) $t->string('field_type', 20)->default('text');
            if (! $s->hasColumn('survey_feature_domains', 'split_policy')) $t->string('split_policy', 30)->default('Default Value');
            if (! $s->hasColumn('survey_feature_domains', 'merge_policy')) $t->string('merge_policy', 30)->default('Default Value');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        foreach (['field_type', 'split_policy', 'merge_policy'] as $c) {
            if ($s->hasColumn('survey_feature_domains', $c)) {
                // SQL Server: drop the default constraint first.
                \Illuminate\Support\Facades\DB::connection('sqlsrv')->statement("DECLARE @n sysname = (SELECT d.name FROM sys.default_constraints d JOIN sys.columns c ON c.object_id = d.parent_object_id AND c.column_id = d.parent_column_id WHERE d.parent_object_id = OBJECT_ID('survey_feature_domains') AND c.name = '$c'); IF @n IS NOT NULL EXEC('ALTER TABLE survey_feature_domains DROP CONSTRAINT ' + @n)");
                $s->table('survey_feature_domains', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
