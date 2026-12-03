<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringAutomationCondition extends Model
{
    protected $table = 'hiring_automation_conditions';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function values(): HasMany
    {
        return $this->hasMany(HiringAutomationConditionValue::class, 'condition_id')->orderBy('position')->orderBy('id');
    }
}
