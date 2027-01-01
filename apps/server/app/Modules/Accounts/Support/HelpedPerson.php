<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Person;

/** One of the people a health worker may help over a number (HelpedPeople): what the page of the worker needs, and no more. */
final readonly class HelpedPerson
{
    private function __construct(public string $id, public string $name, public string $language, public bool $isHolder) {}

    public static function of(Person $person): self
    {
        return new self($person->id, (string) $person->display_name, $person->getAttribute('preferred_language') === 'en' ? 'en' : 'bn', $person->getAttribute('user_id') !== null);
    }
}
