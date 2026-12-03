<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One document template a send_documents action sends (the table has no id).
 */
class HiringAutomationActionDocument extends Model
{
    protected $table = 'hiring_automation_action_documents';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
