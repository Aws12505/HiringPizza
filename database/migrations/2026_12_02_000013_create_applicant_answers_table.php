<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_id')->constrained('applicants')->cascadeOnDelete();
            $table->string('question_key', 64);
            // A multiselect is one row per choice (is_list), in position order.
            $table->unsignedInteger('position')->default(0);
            $table->text('value')->nullable();
            // How to read value back: string, int, float or bool.
            $table->string('value_type', 8)->default('string');
            // A file answer: the private disk path and the original name.
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->boolean('is_list')->default(false);
            $table->timestamps();

            $table->unique(['applicant_id', 'question_key', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_answers');
    }
};
