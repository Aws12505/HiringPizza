<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_event_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('applicant_event_id')->constrained('applicant_events')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            // `document` (label = its name) for documents_sent; the action type
            // for automation_ran (result / error = how it went).
            $table->string('kind', 32);
            $table->string('label')->nullable();
            $table->string('result', 16)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index('applicant_event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_event_items');
    }
};
