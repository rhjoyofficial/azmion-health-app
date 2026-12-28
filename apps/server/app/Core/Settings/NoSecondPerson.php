<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Settings\Contracts\SecondPerson;

/** Fail closed: without a place for the request nobody can be asked, so such a setting stays as it is. */
final class NoSecondPerson implements SecondPerson
{
    public function ask(string $key, mixed $value, string $askedBy, string $reason): bool
    {
        throw InvalidSettingValue::because($key, 'needs a second person, and nobody can be asked');
    }
}
