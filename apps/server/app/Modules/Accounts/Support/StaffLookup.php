<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/**
 * One live look-up, as Support\StaffLookups read it from the staff user's session (plan-WP-08 decision 36): the page it
 * belongs to, the user and person it found (or none), the reason written for it and when it ends; on the accounts page
 * also the other persons whose reading was written and the move by which the account left the number. It holds no phone.
 */
final readonly class StaffLookup
{
    /** @param  list<string>  $otherPersonIds */
    public function __construct(
        public string $id,
        public StaffLookupPage $page,
        public ?string $userId,
        public ?string $personId,
        public ?string $reason,
        public CarbonImmutable $endsAt,
        public array $otherPersonIds = [],
        public ?string $leftByMoveId = null,
    ) {}

    /** @return list<string> the persons whose reading the search wrote: the only ones its page may show */
    public function shownPersonIds(): array
    {
        return $this->personId === null ? $this->otherPersonIds : [$this->personId, ...$this->otherPersonIds];
    }

    /** The search found an account or a person; false is the one "no match" answer. */
    public function found(): bool
    {
        return $this->userId !== null || $this->personId !== null;
    }
}
