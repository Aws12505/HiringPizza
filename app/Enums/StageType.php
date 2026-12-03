<?php

namespace App\Enums;

enum StageType: string
{
    case Collect = 'collect';
    case Review = 'review';
    case Interview = 'interview';
    case Documents = 'documents';
    case Hired = 'hired';
    case Rejected = 'rejected';
}
