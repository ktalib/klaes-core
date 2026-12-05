<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-KLAES File Requests (user, 2026-12-03): the paper file requests made before KLAES
 * (the KLAES File Request Sheet and the File Issuance / Exit Slip), captured as records.
 * Their own table; nothing else reads or writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('sqlsrv')->hasTable('pre_klaes_file_requests')) {
            return;
        }

        Schema::connection('sqlsrv')->create('pre_klaes_file_requests', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 30)->unique();                  // PKFR-2026-00001
            $t->string('slip_type', 60);                            // KLAES File Request Sheet / File Issuance / Exit Slip / Other
            $t->string('slip_type_other', 120)->nullable();
            $t->date('request_date')->nullable();                   // the date on the slip

            // File
            $t->string('file_number', 100);                         // from the global file number selector
            $t->string('file_title', 255)->nullable();
            $t->boolean('file_in_klaes')->default(false);           // the number was found in KLAES at capture
            $t->string('other_file_number', 100)->nullable();       // another number written on the slip (e.g. RES/87/1516)

            // Request
            $t->unsignedBigInteger('request_purpose_id')->nullable();
            $t->string('request_purpose_name', 255)->nullable();
            $t->string('request_purpose_other', 255)->nullable();
            $t->string('request_timeline', 100)->nullable();        // e.g. 2 weeks
            $t->string('priority', 10)->nullable();                 // HIGH / MEDIUM / LOW
            $t->unsignedBigInteger('origin_registry_id')->nullable();
            $t->string('origin_registry_name', 150)->nullable();

            // Requested by
            $t->string('requested_by', 200)->nullable();
            $t->string('requester_rank', 120)->nullable();
            $t->string('requester_department', 150)->nullable();

            // Destination
            $t->string('destination_department', 150)->nullable();
            $t->unsignedBigInteger('receiving_office_id')->nullable();
            $t->string('receiving_office_name', 150)->nullable();
            $t->string('receiving_officer', 200)->nullable();
            $t->string('receiving_officer_rank', 120)->nullable();

            // Signatures on the slip (signed or not, and the date written beside it)
            $t->boolean('requester_signed')->default(false);
            $t->date('requester_signed_date')->nullable();
            $t->boolean('requester_director_signed')->default(false);
            $t->date('requester_director_signed_date')->nullable();
            $t->boolean('director_land_signed')->default(false);
            $t->date('director_land_signed_date')->nullable();

            $t->text('remarks')->nullable();

            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();

            $t->index('file_number');
            $t->index('request_date');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv')->dropIfExists('pre_klaes_file_requests');
    }
};
