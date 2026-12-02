<?php

namespace App\Enums;

enum DocumentFieldType: string
{
    case Text = 'text';
    case Date = 'date';
    case Checkbox = 'checkbox';
    case Initials = 'initials';
    case Signature = 'signature';
    case Ssn = 'ssn';
    case Upload = 'upload';
}
