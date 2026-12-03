<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a list an applicant event carries: a document sent, an action
 * an automation ran.
 */
class ApplicantEventItem extends Model
{
    protected $table = 'applicant_event_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ApplicantEvent::class, 'applicant_event_id');
    }
}
