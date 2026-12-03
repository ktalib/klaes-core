<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2 signatures on survey plans (Kunle, 2026-12-02): with no corrections, the "Checked By" and "Passed By" slots
 * are signed digitally, each by its signer after their Digital Signature Control check (password or OTP), as on
 * Land 12. A reset of stage 2 sets the signatures aside (reset_at); nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('sqlsrv');
        if (! $s->hasTable('survey_plan_signatures')) {
            $s->create('survey_plan_signatures', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('survey_plan_upload_id')->index();
                $t->string('slot', 20);                       // checked | passed
                $t->unsignedBigInteger('user_id');
                $t->string('signer_name')->nullable();
                $t->string('signer_rank')->nullable();
                $t->string('signature_path', 500)->nullable(); // the signature image when signed (Digital Signature Control)
                $t->string('method', 20);                     // password | email | sms
                $t->dateTime('signed_at');
                $t->dateTime('reset_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('survey_plan_signatures');
    }
};
