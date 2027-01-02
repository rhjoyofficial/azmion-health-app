<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** One allergy in the patient's words, from the profile or told today, and what our list knows about these words. */
final readonly class AllergyRow
{
    /** @param  list<string>|null  $contentIds  every content these words name, also through a group; null: we do not know the words */
    public function __construct(public string $text, public ?array $contentIds, public bool $toldToday) {}
}
