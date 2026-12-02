<?php

namespace App\Enums;

enum QuestionType: string
{
    case Text = 'text';
    case Textarea = 'textarea';
    case Select = 'select';
    case Multiselect = 'multiselect';
    case YesNo = 'yes_no';
    case Number = 'number';
    case Date = 'date';
    case Email = 'email';
    case Phone = 'phone';
    case File = 'file';
}
