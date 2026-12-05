<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | GKN > Register File (user, 2026-11-21): a file is accepted into the Survey Department at GKN, then sent to the unit
 | that will work on it: Compensation, GKN (stays), Examination/Verification or Geo-informatics. Not the
 | Examination/Verification register (that one takes Cadastral's verification files). One row per file received;
 | `moves` keeps every send as JSON [{to, at, by}]. Additive: a new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('survey_gkn_register_files')) {
            return;
        }
        Schema::connection('sqlsrv')->create('survey_gkn_register_files', function (Blueprint $t) {
            $t->id();
            $t->string('file_number', 100);
            $t->string('file_title', 300)->nullable();
            $t->string('plot_no', 100)->nullable();
            $t->string('district', 120)->nullable();
            $t->string('lga', 120)->nullable();
            $t->string('received_from', 120)->nullable();
            $t->date('received_at')->nullable();
            $t->string('sent_to', 40);
            $t->dateTime('sent_at')->nullable();
            $t->text('moves')->nullable();
            $t->string('remarks', 1000)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index('file_number');
            $t->index('sent_to');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_gkn_register_files');
    }
};
