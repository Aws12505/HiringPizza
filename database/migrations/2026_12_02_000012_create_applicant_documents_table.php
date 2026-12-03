<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_id')->constrained('applicants')->cascadeOnDelete();
            $table->foreignId('document_template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            $table->string('name');
            // Snapshot of the template body at send time; its fields are
            // snapshotted in applicant_document_fields, what the applicant
            // filled in lives encrypted in applicant_document_values.
            $table->longText('body');
            // DocumentStatus.
            $table->string('status', 16)->default('sent');
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('signer_ip', 45)->nullable();
            $table->text('signer_user_agent')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('pdf_path')->nullable();
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_documents');
    }
};
