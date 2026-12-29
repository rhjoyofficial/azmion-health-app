<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** The text of the yes to the consult that the page showed: its number and its language. */
final readonly class ShownConsent
{
    public function __construct(public int $version, public string $locale) {}
}
