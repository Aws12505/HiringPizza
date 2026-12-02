<?php

namespace App\Models;

use App\Enums\StageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringWorkflowStage extends Model
{
    protected $table = 'hiring_workflow_stages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => StageType::class,
            'settings' => 'array',
            'position' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(HiringWorkflow::class, 'hiring_workflow_id');
    }

    public function automations(): HasMany
    {
        return $this->hasMany(HiringAutomation::class)->orderBy('position')->orderBy('id');
    }

    public function applicants(): HasMany
    {
        return $this->hasMany(Applicant::class, 'hiring_workflow_stage_id');
    }
}
