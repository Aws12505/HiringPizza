<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HiringAutomationRun extends Model
{
    protected $table = 'hiring_automation_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stage_entered_at' => 'datetime',
            'due_at' => 'datetime',
            'ran_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(HiringAutomation::class, 'hiring_automation_id');
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }
}
