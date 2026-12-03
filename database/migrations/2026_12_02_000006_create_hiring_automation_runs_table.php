<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hiring_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_automation_id')->constrained('hiring_automations')->cascadeOnDelete();
            $table->foreignId('applicant_id')->constrained('applicants')->cascadeOnDelete();
            $table->timestamp('stage_entered_at');
            $table->timestamp('due_at');
            $table->timestamp('ran_at')->nullable();
            // done / skipped / failed
            $table->string('result', 16)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['hiring_automation_id', 'applicant_id', 'stage_entered_at'], 'hiring_automation_runs_once_per_entry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiring_automation_runs');
    }
};
