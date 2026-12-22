<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Events\AiListeningChanged;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Switches AI listening alone for a person and keeps the service (plan-WP-08 decision 24, CR-07, FR-ACC-18, PA-96): by
 * the person or a family manager of a dependant, a caregiver never. One row on the current `signup_required` text with
 * the purpose `ai_listening`: `withdrawn` turns it off, `given` turns it on again. No step-up either way: protecting
 * privacy must be easy. A switch that changes nothing writes nothing. Turning it on needs the whole text given: a yes to
 * one purpose of a text the person has withdrawn would be false evidence.
 * After the commit the public event AiListeningChanged tells the listeners.
 */
final class SetAiListening
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly ConsentStatus $status,
        private readonly AiListeningStatus $listening,
        private readonly RecordConsent $record,
        private readonly Clock $clock,
    ) {}

    /**
     * @return bool AiListeningStatus::allowed for the person after the call
     *
     * @throws NotFoundHttpException the actor does not manage this person
     * @throws AccountsProblem consent_required_for_person (409): turning it on while the required text is not given;
     *                         consent_text_changed (409): no text is published to write the answer on
     */
    public function handle(User $actor, string $personId, bool $enabled): bool
    {
        $this->guard->authorize($actor, $personId, Scope::Manage);

        return DB::transaction(function () use ($actor, $personId, $enabled): bool {
            $this->guard->lock($personId);
            $this->guard->authorize($actor, $personId, Scope::Manage);
            $document = $this->status->current(app()->getLocale())->get(AiListeningStatus::KEY);
            // Asked first: also a person who never turned it off alone is not "on" while the whole text is not given.
            if ($enabled && $this->status->stateOf($personId, AiListeningStatus::KEY) !== 'given') {
                throw new AccountsProblem('consent_required_for_person', 409, 'enabled');
            }
            if ($enabled !== $this->listening->withdrawnAlone($personId)) {
                // Off already, or on already (never withdrawn alone counts as on).
                return $this->listening->allowed($personId);
            }
            if ($document === null) {
                throw new AccountsProblem('consent_text_changed', 409, 'enabled');
            }

            $this->record->handle($personId, $document, $enabled ? 'given' : 'withdrawn', 'in_app_tick', 'settings', $actor, purpose: AiListeningStatus::PURPOSE);
            $allowed = $this->listening->allowed($personId);
            $at = $this->clock->now();
            DB::afterCommit(static fn () => AiListeningChanged::dispatch($personId, $allowed, $at));

            return $allowed;
        }, 2);
    }
}
