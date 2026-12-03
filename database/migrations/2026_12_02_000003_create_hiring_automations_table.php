<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hiring_automations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_workflow_stage_id')->constrained('hiring_workflow_stages')->cascadeOnDelete();
            $table->string('name')->nullable();
            // AutomationTrigger.
            $table->string('trigger', 32);
            // 'all' or 'any'; null means no conditions (rows in hiring_automation_conditions).
            $table->string('condition_match', 8)->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->unsignedInteger('idle_hours')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiring_automations');
    }
};
