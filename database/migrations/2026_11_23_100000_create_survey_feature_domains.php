<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Domains on the survey maps (user, 2026-11-23): a drop-down list created or imported once (Domains tool on the map
 * toolbar) and reused by any feature layer field, like an ArcGIS domain. Shared by everyone who uses the maps; only
 * its creator or a Super Admin changes it. Fields link to it ({kind: saved, id}), so a change reaches every field.
 * Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if ($s->hasTable('survey_feature_domains')) return;
        $s->create('survey_feature_domains', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('description', 255)->nullable();
            $t->text('coded_values');                   // JSON: ["Residential", "Commercial", ...]
            $t->string('source', 20)->default('typed'); // typed | imported
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('created_by_name')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_feature_domains');
    }
};
