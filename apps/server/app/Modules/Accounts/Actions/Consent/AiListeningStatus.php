<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Modules\Accounts\Actions\ConsentStatus;

/**
 * The ONE read of "may the AI listen to this person's consults" (plan-WP-08 decision 24, CR-07, FR-ACC-18). True only
 * when BOTH hold: the person's latest whole-text answer on `signup_required` is `given`, AND their latest answer on the
 * purpose `ai_listening` alone, if there is one, is not `withdrawn`. A purpose withdrawn alone stays off across new
 * versions of the text until the person gives it back. WP-12 and WP-16 copy the answer onto the consult.
 */
final class AiListeningStatus
{
    public const string KEY = 'signup_required';

    public const string PURPOSE = 'ai_listening';

    public function __construct(private readonly ConsentStatus $status) {}

    public function allowed(string $personId): bool
    {
        return $this->status->stateOf($personId, self::KEY) === 'given' && ! $this->withdrawnAlone($personId);
    }

    /** The person turned AI listening off alone and has not turned it on again ("AI listening: off (your choice)"). */
    public function withdrawnAlone(string $personId): bool
    {
        return $this->status->stateOf($personId, self::KEY, self::PURPOSE) === 'withdrawn';
    }
}
