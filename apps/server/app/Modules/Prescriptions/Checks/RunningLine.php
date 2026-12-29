<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** A medicine of another prescription of Dorodi that still runs for this person. */
final readonly class RunningLine
{
    /** @param  list<Content>  $contents */
    public function __construct(public string $itemId, public string $name, public string $number, public array $contents) {}
}
