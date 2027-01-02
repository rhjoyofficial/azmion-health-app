<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

/** Why the helper says no, as `ai_chat_messages.refusal_reason` (spec/07 section 7.2). */
enum Refusal: string
{
    case SwitchOff = 'switch_off';
    case DoseChange = 'dose_change';
    case DiagnosisRequest = 'diagnosis_request';
    case OutOfScope = 'out_of_scope';
    case NotOwnMedicine = 'not_own_medicine';
    case NotOwnValue = 'not_own_value';
    case BetterDoctor = 'better_doctor';
    case NoApprovedText = 'no_approved_text';
}
