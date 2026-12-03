<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_id')->constrained('applicants')->cascadeOnDelete();
            $table->string('type', 48);
            // user / system / applicant
            $table->string('actor', 16);
            $table->unsignedBigInteger('user_id')->nullable();
            // What the event is about, one plain column per fact. Which ones an
            // event type fills is listed in ApplicantEvent::SHAPES; ids are
            // history, so there are no foreign keys. Lists go to
            // applicant_event_items.
            $table->string('source')->nullable();
            $table->unsignedBigInteger('stage_id')->nullable();
            $table->unsignedBigInteger('from_stage_id')->nullable();
            $table->string('from_stage')->nullable();
            $table->unsignedBigInteger('to_stage_id')->nullable();
            $table->string('to_stage')->nullable();
            $table->text('reason')->nullable();
            // The text of a note.
            $table->text('body')->nullable();
            $table->unsignedBigInteger('from_user_id')->nullable();
            $table->string('from_name')->nullable();
            $table->unsignedBigInteger('to_user_id')->nullable();
            $table->string('to_name')->nullable();
            $table->string('subject')->nullable();
            $table->unsignedBigInteger('message_template_id')->nullable();
            $table->unsignedBigInteger('automation_id')->nullable();
            $table->string('automation_name')->nullable();
            $table->string('trigger', 32)->nullable();
            // The automation run: done / failed.
            $table->string('result', 16)->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('slot_id')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->string('location')->nullable();
            // The interview outcome status: attended / no_show / cancelled.
            $table->string('outcome', 16)->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('document_name')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->timestamps();

            $table->index(['applicant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_events');
    }
};
