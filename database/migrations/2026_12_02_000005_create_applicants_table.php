<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_opening_id')->constrained('job_openings')->cascadeOnDelete();
            $table->foreignId('hiring_workflow_stage_id')->constrained('hiring_workflow_stages')->restrictOnDelete();
            // ApplicantStatus.
            $table->string('status', 16)->default('active');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email');
            $table->string('phone')->nullable();
            $table->json('answers')->nullable();
            $table->string('resume_path')->nullable();
            $table->string('resume_name')->nullable();
            // The plain portal token is kept encrypted so the link can be re-sent;
            // lookups go through the sha256 hash.
            $table->text('portal_token');
            $table->string('portal_token_hash', 64)->unique();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('source')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->timestamp('stage_entered_at');
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('hired_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamps();

            $table->index(['job_opening_id', 'status']);
            $table->index('hiring_workflow_stage_id');
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicants');
    }
};
