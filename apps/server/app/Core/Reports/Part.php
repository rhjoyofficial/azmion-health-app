<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** What a number can be divided by, and what a report can be narrowed to. */
enum Part: string
{
    case Day = 'day';
    case Month = 'month';

    /** The speciality. */
    case Field = 'field';
    case Doctor = 'doctor';

    /** Video, audio or chat. */
    case Mode = 'mode';
    case Kind = 'kind';

    /** Which side did it: the patient, the doctor, the office. */
    case By = 'by';
    case Topic = 'topic';
    case Reason = 'reason';
}
