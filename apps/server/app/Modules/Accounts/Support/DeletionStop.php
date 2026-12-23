<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/** One reason why a deletion may not go on now (DeletionChecks; the table of plan-WP-08 decision 33). */
final readonly class DeletionStop
{
    /**
     * @param  string  $refusal  what the accept answers: a code of `accounts_errors`
     * @param  string|null  $stoppedBy  what is stored in `stopped_by` later; null: there is nothing to stop, the job does nothing
     * @param  list<string>  $blockers  for `erasure_blocked`: the word of every part that still needs the data; a page shows a sentence for each, never the word
     * @param  CarbonImmutable|null  $until  for `dependant_restorable`: until when the family can bring the person back
     * @param  bool  $cancelsRequest  the consent was given again: the accept also sets the request `cancelled`
     */
    public function __construct(
        public string $refusal,
        public ?string $stoppedBy,
        public array $blockers = [],
        public ?CarbonImmutable $until = null,
        public bool $cancelsRequest = false,
    ) {}
}
