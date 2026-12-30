<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/** The three points of the doctor (FR-CALL-11); the database holds the same list. */
final class CallChecklist
{
    public const string ADULT = 'adult_present_for_child';

    /** @var list<string> */
    public const array KEYS = ['said_name_degree', 'confirmed_age_identity', self::ADULT];
}
