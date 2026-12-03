<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringAutomationAction extends Model
{
    protected $table = 'hiring_automation_actions';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'stage_id' => 'integer',
            'message_template_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function roles(): HasMany
    {
        return $this->hasMany(HiringAutomationActionRole::class, 'action_id')->orderBy('position')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(HiringAutomationActionDocument::class, 'action_id')->orderBy('position');
    }
}
