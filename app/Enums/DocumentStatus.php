<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Sent = 'sent';
    case Viewed = 'viewed';
    case Completed = 'completed';
}
