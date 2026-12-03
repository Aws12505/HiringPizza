<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HiringStageQuestion extends Model
{
    protected $table = 'hiring_stage_questions';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'required' => 'boolean',
        ];
    }

    public function options(): HasMany
    {
        return $this->hasMany(HiringStageQuestionOption::class)->orderBy('position')->orderBy('id');
    }
}
