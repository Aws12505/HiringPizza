<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fill field of a document template. DocumentTemplate::$fields is the list
 * built from these.
 */
class DocumentTemplateField extends Model
{
    protected $table = 'document_template_fields';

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

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }
}
