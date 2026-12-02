<?php

namespace App\Models;

use App\Enums\StageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringWorkflow extends Model
{
    protected $table = 'hiring_workflows';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function stages(): HasMany
    {
        return $this->hasMany(HiringWorkflowStage::class)->orderBy('position')->orderBy('id');
    }

    public function openings(): HasMany
    {
        return $this->hasMany(JobOpening::class);
    }

    /**
     * Every workflow starts with a collect stage: where a new applicant lands.
     */
    public function firstStage(): ?HiringWorkflowStage
    {
        return $this->stages()->first();
    }

    public function hiredStage(): ?HiringWorkflowStage
    {
        return $this->stages()->where('type', StageType::Hired->value)->first();
    }

    public function rejectedStage(): ?HiringWorkflowStage
    {
        return $this->stages()->where('type', StageType::Rejected->value)->first();
    }
}
