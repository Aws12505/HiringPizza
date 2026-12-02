<?php

namespace App\Models;

use App\Enums\ApplicantStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Applicant extends Model
{
    protected $table = 'applicants';

    protected $guarded = [];

    protected $hidden = [
        'portal_token',
        'portal_token_hash',
        'resume_path',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApplicantStatus::class,
            'answers' => 'array',
            'portal_token' => 'encrypted',
            'stage_entered_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'hired_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'rejected_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function opening(): BelongsTo
    {
        return $this->belongsTo(JobOpening::class, 'job_opening_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflowStage::class, 'hiring_workflow_stage_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ApplicantEvent::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(InterviewBooking::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class);
    }

    public function automationRuns(): HasMany
    {
        return $this->hasMany(HiringAutomationRun::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
