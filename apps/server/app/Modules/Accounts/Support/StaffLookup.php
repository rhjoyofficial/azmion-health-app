<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/**
 * One live look-up, as Support\StaffLookups read it from the staff user's session (plan-WP-08 decision 36): the page it
 * belongs to, the user and person it found (or none), the reason written for it and when it ends. It holds no phone.
 */
final readonly class StaffLookup
{
    public function __construct(
        public string $id,
        public StaffLookupPage $page,
        public ?string $userId,
        public ?string $personId,
        public ?string $reason,
        public CarbonImmutable $endsAt,
    ) {}

    /** The search found an account or a person; false is the one "no match" answer. */
    public function found(): bool
    {
        return $this->userId !== null || $this->personId !== null;
    }
}
