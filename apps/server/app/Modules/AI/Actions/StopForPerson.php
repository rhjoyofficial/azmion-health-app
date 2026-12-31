<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Calls\Support\ConsultFacts;

/**
 * "The AI may not listen to me" (plan-WP-20 decision 9, CR-07): in every consult of this person that is not closed, the AI stops and what
 * it made goes (StopForConsult). Closed consults keep theirs.
 */
final class StopForPerson
{
    public function __construct(private readonly ConsultFacts $consults, private readonly AiListeningStatus $listening, private readonly StopForConsult $stop) {}

    public function handle(string $personId): void
    {
        // They may have said yes again before this ran.
        if ($this->listening->allowed($personId)) {
            return;
        }
        foreach ($this->consults->openOf($personId) as $consultId) {
            $this->stop->handle($consultId);
        }
    }
}
