<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the applicant filled in, one row per field (SSN, signature, ...).
        Schema::create('applicant_document_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_document_id')->constrained('applicant_documents')->cascadeOnDelete();
            $table->string('field_key', 64);
            // Encrypted by the model. A checkbox is stored as 1 / 0.
            $table->text('value')->nullable();
            // An upload field: the private disk path, the original name, its
            // mime type and size.
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->timestamps();

            $table->unique(['applicant_document_id', 'field_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_document_values');
    }
};
