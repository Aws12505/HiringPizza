<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the applicant filled in for one field of a document (SSN, signature,
 * ...). The value is encrypted at rest; it is never logged or returned as is.
 */
class ApplicantDocumentValue extends Model
{
    protected $table = 'applicant_document_values';

    protected $guarded = [];

    protected $hidden = [
        'value',
        'file_path',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
            'file_size' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ApplicantDocument::class, 'applicant_document_id');
    }
}
