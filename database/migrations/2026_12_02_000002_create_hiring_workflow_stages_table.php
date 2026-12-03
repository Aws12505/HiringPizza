<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hiring_workflow_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_workflow_id')->constrained('hiring_workflows')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('name');
            // StageType: collect, review, interview, documents, hired, rejected.
            $table->string('type', 32);
            // Interview stages only (null elsewhere). Collect questions and documents
            // stages live in hiring_stage_questions / hiring_stage_document_templates.
            $table->string('location')->nullable();
            $table->unsignedInteger('min_notice_hours')->nullable();
            $table->timestamps();

            $table->index(['hiring_workflow_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiring_workflow_stages');
    }
};
