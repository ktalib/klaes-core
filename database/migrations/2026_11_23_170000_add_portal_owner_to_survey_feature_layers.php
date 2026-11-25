<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KN-MLPP-SG portal layers on the KLAES server (user, 2026-11-23: "on the portal the save as should be 3 too"; seen by
 * the surveyor's company and KLAES staff). A layer made on the portal records the portal account and its company; a
 * shape drawn on the portal records the portal account. Staff layers leave these blank. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_layers') && ! $s->hasColumn('survey_feature_layers', 'portal_account_id')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->unsignedBigInteger('portal_account_id')->nullable();
                $t->unsignedBigInteger('portal_company_id')->nullable();
                $t->index(['portal_company_id', 'portal_account_id'], 'survey_feature_layers_portal_idx');
            });
        }
        if ($s->hasTable('survey_layer_features') && ! $s->hasColumn('survey_layer_features', 'portal_account_id')) {
            $s->table('survey_layer_features', function (Blueprint $t) {
                $t->unsignedBigInteger('portal_account_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasColumn('survey_layer_features', 'portal_account_id')) {
            $s->table('survey_layer_features', fn (Blueprint $t) => $t->dropColumn('portal_account_id'));
        }
        if ($s->hasColumn('survey_feature_layers', 'portal_account_id')) {
            $s->table('survey_feature_layers', function (Blueprint $t) {
                $t->dropIndex('survey_feature_layers_portal_idx');
                $t->dropColumn(['portal_account_id', 'portal_company_id']);
            });
        }
    }
};
