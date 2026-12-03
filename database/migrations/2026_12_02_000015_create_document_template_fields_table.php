<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_template_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('key', 64);
            $table->string('label');
            // DocumentFieldType.
            $table->string('type', 16);
            $table->boolean('required')->default(false);
            // first_name, last_name, full_name, email, phone or today.
            $table->string('prefill')->nullable();
            $table->timestamps();

            $table->unique(['document_template_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_template_fields');
    }
};
