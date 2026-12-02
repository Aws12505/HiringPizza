<?php

namespace App\Enums;

enum ApplicantStatus: string
{
    case Active = 'active';
    case Hired = 'hired';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
}
