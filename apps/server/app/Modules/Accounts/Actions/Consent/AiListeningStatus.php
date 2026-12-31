<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Events\AiListeningChanged;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The ONE read of "may the AI listen to this person's consults" (plan-WP-08 decision 24, CR-07, FR-ACC-18). True only
 * when ALL hold: the person's latest whole-text answer on `signup_required` is `given`, their latest answer on the
 * purpose `ai_listening` alone, if there is one, is not `withdrawn`, AND the required consent is current. While a new
 * version waits the answer is no, but the choice stays stored: it counts again once the new version is accepted, and a
 * purpose withdrawn alone stays off until the person gives it back. WP-12 and WP-16 copy the answer onto the consult.
 *
 * A publish changes the answer of everybody and sends no event: a consult that runs keeps the answer it began with.
 * `during()` is how a consent is written: it tells the listeners after the commit when the answer changed.
 */
final class AiListeningStatus
{
    public const string KEY = 'signup_required';

    public const string PURPOSE = 'ai_listening';

    public function __construct(private readonly ConsentStatus $status, private readonly Clock $clock) {}

    public function allowed(string $personId): bool
    {
        return $this->chosen($personId) && $this->status->isCurrentFor($personId);
    }

    /**
     * For a consult that began with a yes: has the person not taken it back since? A newer text that nobody has answered yet changes
     * nothing here ("a consult that runs keeps the answer it began with").
     */
    public function isStillWanted(string $personId): bool
    {
        return $this->chosen($personId);
    }

    /**
     * Runs a write of this person's consents and dispatches AiListeningChanged once, after the commit, when the answer is
     * another one than before. Call it inside the transaction, under the person lock. The person's own choice is compared
     * too: while a new version waits allowed() is no before and after a withdrawal, and a consult that began before that
     * version must still hear it.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function during(string $personId, Closure $write): mixed
    {
        $before = [$this->chosen($personId), $this->allowed($personId)];
        $result = $write();
        $allowed = $this->allowed($personId);
        if ($before !== [$this->chosen($personId), $allowed]) {
            $at = $this->clock->now();
            DB::afterCommit(static fn () => AiListeningChanged::dispatch($personId, $allowed, $at));
        }

        return $result;
    }

    /** What the person chose, whatever the version: the whole text is given and the purpose is not withdrawn alone. */
    private function chosen(string $personId): bool
    {
        return $this->status->stateOf($personId, self::KEY) === 'given' && ! $this->withdrawnAlone($personId);
    }

    /** The person turned AI listening off alone and has not turned it on again ("AI listening: off (your choice)"). */
    public function withdrawnAlone(string $personId): bool
    {
        return $this->status->stateOf($personId, self::KEY, self::PURPOSE) === 'withdrawn';
    }
}
