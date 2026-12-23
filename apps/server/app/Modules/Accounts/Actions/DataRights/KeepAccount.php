<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DeletionLocks;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Accounts\Support\SwitchOn;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Closure;

/**
 * The two answers at the sign-in gate of a switched-off account (plan-WP-08 decision 51, CR-28), on a ticket past the phone
 * code AND the PIN. Nobody is signed in here: after "Keep" the sign-in goes on from the same ticket to its next gate.
 *
 * handle(): "Keep". The deletion is cancelled and the login open again; the required tick is asked when it does not stand
 * (decision 24). The accept took nothing apart, so everything is as it was. It works until the erasure has committed.
 * confirmDeletion(): "Delete it on that date". No date and no status moves: the ticket is spent and the answer written down,
 * so a thief with the phone cannot make the record go sooner.
 */
final class KeepAccount
{
    public function __construct(
        private readonly SignInFlow $flow,
        private readonly ConsumeTicket $tickets,
        private readonly DeletionLocks $locks,
        private readonly SwitchOn $switchOn,
        private readonly ConsentStatus $consent,
        private readonly RecordConsentTicks $ticksOf,
        private readonly DeletionNotices $notices,
        private readonly AuditLogger $audit,
        private readonly AuditContext $context,
    ) {}

    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     *
     * @throws CodeProblem|AuthProblem|AccountsProblem
     */
    public function handle(Surface $surface, string $ticket, array $ticks, array $versions, string $shownLocale): User
    {
        return $this->atGate($surface, $ticket, function (User $user, Person $person, DataRightsRequest $request) use ($ticks, $versions, $shownLocale): User {
            // The request first, the tick last: a tick given again must find no open deletion of the withdrawal to cancel.
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->switchOn->login($person);
            if ($this->consent->stateOf($person->id, 'signup_required') !== 'given') {
                $this->agree($user->refresh(), $person, $ticks, $versions, $shownLocale);
            }
            $this->audit->audit('deletion.kept', $request, before: ['status' => 'switched_off'], after: ['status' => 'cancelled', 'person_id' => $person->id, 'user_id' => $user->id]);
            $this->notices->kept($request);

            return $user->refresh();
        });
    }

    /** @throws CodeProblem|AuthProblem|AccountsProblem */
    public function confirmDeletion(Surface $surface, string $ticket): void
    {
        $this->atGate($surface, $ticket, function (User $user, Person $person, DataRightsRequest $request) use ($surface, $ticket): void {
            $this->tickets->consume($ticket, TicketKind::SecondStep, $surface, null, $user->id);
            $this->audit->audit('deletion.confirmed_by_person', $request, after: ['person_id' => $person->id, 'user_id' => $user->id]);
        });
    }

    /**
     * Runs $work for whoever stands at the gate, asked before the locks for the quick answer and again under them: the
     * ticket may be spent, the number moved, the account locked, kept or erased in between.
     *
     * @template T
     *
     * @param  Closure(User, Person, DataRightsRequest): T  $work
     * @return T
     */
    private function atGate(Surface $surface, string $ticket, Closure $work): mixed
    {
        $personId = Person::query()->where('user_id', $this->userOf($surface, $ticket)->id)->value('id');

        return $this->locks->run(is_string($personId) ? $personId : throw CodeProblem::ticketInvalid(), function (Person $person) use ($surface, $ticket, $work): mixed {
            $user = $this->userOf($surface, $ticket);
            $found = SwitchedOff::requestsOf([$person->id])[$person->id] ?? null;
            $request = $found === null || $person->user_id !== $user->id ? null
                : DataRightsRequest::query()->whereKey($found->id)->where('status', 'switched_off')->lockForUpdate()->first();
            if ($request === null) {
                throw CodeProblem::ticketInvalid();
            }
            // Nobody is signed in yet, so the audit row names the role and, in its values, the login.
            $this->context->setActorRole('PAT');

            return $work($user, $person, $request);
        });
    }

    private function userOf(Surface $surface, string $ticket): User
    {
        $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
        if (User::query()->whereKey((string) $row->getAttribute('user_id'))->where('status', 'erased')->exists()) {
            throw new AccountsProblem('account_deleted', 409);
        }

        return $this->flow->atGate($surface, $ticket, SignInStep::GateSwitchedOff);
    }

    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     */
    private function agree(User $user, Person $person, array $ticks, array $versions, string $shownLocale): void
    {
        try {
            $this->ticksOf->handle($user, $person->id, $ticks, $versions, $shownLocale, 'reconsent', null);
        } catch (AuthProblem $problem) {
            throw $problem->problem === 'consent_required' ? new AccountsProblem('keep_needs_consent', 422) : $problem;
        }
    }
}
