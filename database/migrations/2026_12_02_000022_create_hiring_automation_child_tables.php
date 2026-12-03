<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The rules of an automation, in order. hiring_automations.condition_match
        // says whether all or any of them must pass.
        Schema::create('hiring_automation_conditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_automation_id')->constrained('hiring_automations')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('field', 96);
            $table->string('op', 24);
            // The value as text, with its kind so it reads back as it was sent:
            // null (no value), string, int, float, bool or list (rows in
            // hiring_automation_condition_values).
            $table->text('value')->nullable();
            $table->string('value_type', 8)->nullable();
        });

        // The items of a list value (the "in" operator), in order.
        Schema::create('hiring_automation_condition_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('condition_id')->constrained('hiring_automation_conditions')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('value');
        });

        // The actions of an automation, in order. Only the columns of the action's
        // own type are filled: move_to_stage (stage_id), reject (reason), send_email
        // (message_template_id), notify_roles (title, body, roles), assign_owner
        // (user_id), send_documents (documents).
        Schema::create('hiring_automation_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hiring_automation_id')->constrained('hiring_automations')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('type', 24);
            $table->foreignId('stage_id')->nullable()->constrained('hiring_workflow_stages')->nullOnDelete();
            $table->foreignId('message_template_id')->nullable()->constrained('message_templates')->nullOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('reason')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
        });

        Schema::create('hiring_automation_action_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('action_id')->constrained('hiring_automation_actions')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('role');
        });

        Schema::create('hiring_automation_action_documents', function (Blueprint $table) {
            $table->foreignId('action_id')->constrained('hiring_automation_actions')->cascadeOnDelete();
            $table->foreignId('document_template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->unsignedInteger('position');

            $table->primary(['action_id', 'document_template_id'], 'hiring_automation_action_documents_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hiring_automation_action_documents');
        Schema::dropIfExists('hiring_automation_action_roles');
        Schema::dropIfExists('hiring_automation_actions');
        Schema::dropIfExists('hiring_automation_condition_values');
        Schema::dropIfExists('hiring_automation_conditions');
    }
};
