<?php

namespace App\Models;

use App\Enums\AutomationTrigger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringAutomation extends Model
{
    protected $table = 'hiring_automations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'trigger' => AutomationTrigger::class,
            'conditions' => 'array',
            'actions' => 'array',
            'delay_minutes' => 'integer',
            'idle_hours' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflowStage::class, 'hiring_workflow_stage_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(HiringAutomationRun::class);
    }
}
