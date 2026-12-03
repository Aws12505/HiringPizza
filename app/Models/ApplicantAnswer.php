<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer of an applicant (a choice of a multiselect is one row each).
 * Applicant::$answers is the map built from these.
 */
class ApplicantAnswer extends Model
{
    protected $table = 'applicant_answers';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_list' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }
}
