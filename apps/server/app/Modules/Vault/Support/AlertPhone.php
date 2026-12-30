<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** Whom a doctor calls about an alert. No number: nobody of theirs has one, and the page says so. */
final readonly class AlertPhone
{
    /** @param  bool  $isOwn  the patient's own number; else that of somebody of their family, whom the page names */
    public function __construct(public ?string $number, public ?string $whose, public bool $isOwn) {}
}
