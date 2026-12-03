<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fill field of a sent document, as the template had it at send time.
 * ApplicantDocument::$fields is the list built from these.
 */
class ApplicantDocumentField extends Model
{
    protected $table = 'applicant_document_fields';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'required' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ApplicantDocument::class, 'applicant_document_id');
    }
}
