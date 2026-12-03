<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('hiring_workflow_id')->constrained('hiring_workflows')->restrictOnDelete();
            $table->string('title');
            $table->string('slug')->unique();
            $table->string('location_label')->nullable();
            // Sanitized HTML (App\Support\RichText).
            $table->longText('description')->nullable();
            $table->decimal('pay_min', 8, 2)->nullable();
            $table->decimal('pay_max', 8, 2)->nullable();
            // hour / year
            $table->string('pay_period', 16)->nullable();
            // W2 / 1099
            $table->string('employment_type', 16)->nullable();
            $table->string('shift_type', 16)->nullable();
            $table->string('availability_type', 32)->nullable();
            // OpeningStatus.
            $table->string('status', 16)->default('draft');
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_openings');
    }
};
