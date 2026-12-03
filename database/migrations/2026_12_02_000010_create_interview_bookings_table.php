<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interview_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interview_slot_id')->constrained('interview_slots')->cascadeOnDelete();
            $table->foreignId('applicant_id')->constrained('applicants')->cascadeOnDelete();
            // BookingStatus.
            $table->string('status', 16)->default('booked');
            $table->timestamp('reminder_sent_at')->nullable();
            $table->text('outcome_note')->nullable();
            $table->timestamps();

            $table->index('applicant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interview_bookings');
    }
};
