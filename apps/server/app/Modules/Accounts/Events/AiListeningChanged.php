<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * PUBLIC event of Accounts (plan-WP-08 decision 24, CR-07): the answer of AiListeningStatus for a person changed: the
 * switch alone, all of the required tick withdrawn, or given again. A publish sends none. Dispatched after the
 * commit of the consent row, so a listener never acts on a change that was rolled back. WP-16 and WP-20 listen: a live
 * consult of this person stops its AI at once (FL-60 step 3). `allowed` is AiListeningStatus::allowed after the change.
 * Ids and a yes or no only: no name, no health data.
 */
final readonly class AiListeningChanged
{
    use Dispatchable;

    public function __construct(
        public string $personId,
        public bool $allowed,
        public CarbonImmutable $at,
    ) {}
}
