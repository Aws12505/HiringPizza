<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The questions of a collect stage, in order.
        Schema::create('hiring_stage_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_workflow_stage_id')->constrained('hiring_workflow_stages')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('key', 64);
            $table->string('label');
            // QuestionType.
            $table->string('type', 16);
            $table->boolean('required')->default(false);
            $table->text('help')->nullable();

            $table->unique(['hiring_workflow_stage_id', 'key']);
        });

        // The choices of a select or multiselect question, in order.
        Schema::create('hiring_stage_question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_stage_question_id')->constrained('hiring_stage_questions')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('value');
        });

        // The document templates a documents stage sends on entry, in order.
        Schema::create('hiring_stage_document_templates', function (Blueprint $table) {
            $table->foreignId('hiring_workflow_stage_id')->constrained('hiring_workflow_stages')->cascadeOnDelete();
            $table->foreignId('document_template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->unsignedInteger('position');

            $table->primary(['hiring_workflow_stage_id', 'document_template_id'], 'hiring_stage_document_templates_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiring_stage_document_templates');
        Schema::dropIfExists('hiring_stage_question_options');
        Schema::dropIfExists('hiring_stage_questions');
    }
};
