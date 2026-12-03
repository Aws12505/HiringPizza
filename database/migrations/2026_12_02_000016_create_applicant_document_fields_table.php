<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The template's fields as they were when the document was sent.
        Schema::create('applicant_document_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_document_id')->constrained('applicant_documents')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('key', 64);
            $table->string('label');
            // DocumentFieldType.
            $table->string('type', 16);
            $table->boolean('required')->default(false);
            $table->string('prefill')->nullable();
            $table->timestamps();

            $table->unique(['applicant_document_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_document_fields');
    }
};
