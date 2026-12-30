<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** What the bank says about every number a refund had before (EarlierNumbers), the strongest word first. */
enum EarlierSays
{
    /** One of them has reached the patient. It wins over everything the others say. */
    case Arrived;

    /** One of them is on its way. */
    case OnItsWay;

    /** About at least one of them nobody knows. That is not a no. */
    case Unknown;

    /** No to every one of them, or there is none: only now may the money leave. */
    case Nothing;
}
