<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One document template a documents stage sends (the table has no id).
 */
class HiringStageDocumentTemplate extends Model
{
    protected $table = 'hiring_stage_document_templates';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
