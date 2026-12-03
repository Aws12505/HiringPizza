<?php

namespace App\Models;

use App\Enums\AvailabilityType;
use App\Enums\OpeningStatus;
use App\Enums\ShiftType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobOpening extends Model
{
    protected $table = 'job_openings';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => OpeningStatus::class,
            'shift_type' => ShiftType::class,
            'availability_type' => AvailabilityType::class,
            'pay_min' => 'decimal:2',
            'pay_max' => 'decimal:2',
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflow::class, 'hiring_workflow_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function applicants(): HasMany
    {
        return $this->hasMany(Applicant::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(InterviewSlot::class);
    }
}
