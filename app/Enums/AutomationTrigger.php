<?php

namespace App\Enums;

enum AutomationTrigger: string
{
    case EnteredStage = 'entered_stage';
    case AnswersSubmitted = 'answers_submitted';
    case Idle = 'idle';
    case InterviewBooked = 'interview_booked';
    case InterviewAttended = 'interview_attended';
    case InterviewNoShow = 'interview_no_show';
    case DocumentsCompleted = 'documents_completed';
}
