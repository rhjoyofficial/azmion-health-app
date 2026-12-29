<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/** Whom a consult is about, for the page of its call: PersonFacts::forConsult(). */
final readonly class ConsultPerson
{
    public function __construct(public ?string $name, public ?CarbonImmutable $birthDate, public ?string $sex) {}
}
