<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Save to › KLAES server: layer inside a Geodatabase (user, 2026-11-24: the fourth Save to option, web and portal):
 * a server layer can sit in a named geodatabase on the KLAES server, optionally inside a feature dataset, as in a
 * File Geodatabase. The Data Catalog lists them as Geodatabase › Feature dataset › feature class and downloads one
 * as a .gdb. Null = an ordinary server layer. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'geodatabase')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->string('geodatabase', 60)->nullable();
                $t->string('feature_dataset', 60)->nullable();
                $t->index('geodatabase');
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_feature_layers', 'geodatabase')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->dropIndex(['geodatabase']);
                $t->dropColumn(['geodatabase', 'feature_dataset']);
            });
        }
    }
};
