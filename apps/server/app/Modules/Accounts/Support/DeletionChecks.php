<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The ONE list of reasons why a person may not be switched off, warned or erased now (plan-WP-08 decision 33): the accept,
 * the last notice and the end ask the same list, so nothing is erased that could not have been accepted. The first reason in
 * the order of the plan's table is the answer; null means that nothing stands in the way.
 *
 * It only reads. Whoever asks holds the locks of the lock order (groups, persons, users, ... the request) and gives the
 * request as it stands under them; the answer is true until that transaction ends. A module adds its own reason with an
 * ErasureBlocker, never here. What cannot be found out counts as a reason.
 */
final class DeletionChecks
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly Families $families,
        private readonly LegalHolds $holds,
        private readonly PersonDataRegistry $registry,
        private readonly PersonDataMap $map,
        private readonly ConsentStatus $consent,
        private readonly SmsSender $sms,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** Before an admin's accept. The state it starts from (`received` or `in_progress`) is the Action's own question. */
    public function atAccept(DataRightsRequest $request, User $acceptedBy): ?DeletionStop
    {
        if (! in_array($request->status, DataRequests::OPEN, true)) {
            return new DeletionStop('request_cancelled', null);
        }

        return $this->common($request)
            ?? $this->withoutTexts()
            ?? ($request->getAttribute('origin') === 'operations' && $request->requested_by === $acceptedBy->id ? new DeletionStop('same_person', null) : null);
    }

    /** Before the last notice: no text names a date while something already stands in its way. */
    public function atNotice(DataRightsRequest $request): ?DeletionStop
    {
        return $this->whileOff($request) ?? $this->withoutTexts();
    }

    /** Before the erasure, under its locks. */
    public function atEnd(DataRightsRequest $request): ?DeletionStop
    {
        return $this->whileOff($request);
    }

    private function whileOff(DataRightsRequest $request): ?DeletionStop
    {
        return $request->status === 'switched_off' ? $this->common($request) : new DeletionStop('request_cancelled', null);
    }

    /** The rows of the table that count at every moment, in its order. */
    private function common(DataRightsRequest $request): ?DeletionStop
    {
        if ($request->type !== 'deletion') {
            throw new LogicException('only a deletion request is checked for a deletion');
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the reasons against a deletion are asked under the locks of the transaction that acts on them');
        }
        $person = Person::query()->findOrFail($request->person_id);
        $login = $person->user_id === null ? null : User::query()->findOrFail($person->user_id);

        return match (true) {
            $this->holds->blocks($person->id) => new DeletionStop('legal_hold', 'legal_hold'),
            $login !== null && $this->isLastKeeper($person->id) => new DeletionStop('last_adult_with_dependants', 'last_adult'),
            ($blockers = $this->blockers($person)) !== [] => new DeletionStop('erasure_blocked', $blockers[0], $blockers),
            $this->isAcceptedAgain($request) => new DeletionStop('request_cancelled', 'consent_given', cancelsRequest: true),
            ($until = $this->restorableUntil($person)) !== null => new DeletionStop('dependant_restorable', 'dependant_restorable', until: $until),
            $this->exportIsOpen($person->id) => new DeletionStop('export_open', 'export_open'),
            $login?->status === 'locked' => new DeletionStop('account_locked', 'account_locked'),
            $login !== null && self::numberMoveIsOpen($login->id) => new DeletionStop('number_move_open', 'number_move_open'),
            $login === null && $person->deleted_at === null && $this->keepers($person->id) === [] => new DeletionStop('no_manager', 'no_manager'),
            $this->requests->askerRight($request) !== AskerRight::Holds => new DeletionStop('requester_not_entitled', 'requester_not_entitled'),
            default => null,
        };
    }

    /**
     * The people who can press "Keep" for this dependant now: a live manager with an active login and no open number move.
     *
     * @return list<User>
     */
    public function keepers(string $personId): array
    {
        return array_values(array_filter($this->families->managersOfId($personId),
            fn (User $user): bool => $user->status === 'active' && ! self::numberMoveIsOpen($user->id)));
    }

    private function withoutTexts(): ?DeletionStop
    {
        return $this->sms->available() ? null : new DeletionStop('sms_unavailable', 'sms_unavailable');
    }

    /**
     * The person is the last one who can keep the dependants of a family: no other adult of it has the manage right, an
     * active login and a record in use. A dependant who is switched off counts as one, else nobody could keep the child.
     */
    private function isLastKeeper(string $personId): bool
    {
        $open = SwitchedOff::openSql('op');

        return (bool) DB::scalar(<<<SQL
            SELECT EXISTS (
                SELECT 1 FROM family_members m
                WHERE m.person_id = ? AND m.left_at IS NULL AND m.member_role IN ('holder', 'adult') AND m.can_manage_dependants
                  AND EXISTS (SELECT 1 FROM family_members d WHERE d.family_group_id = m.family_group_id AND d.member_role = 'dependant' AND d.left_at IS NULL)
                  AND NOT EXISTS (
                      SELECT 1 FROM family_members o
                      JOIN persons op ON op.id = o.person_id
                      JOIN users ou ON ou.id = op.user_id
                      WHERE o.family_group_id = m.family_group_id AND o.person_id <> m.person_id AND o.left_at IS NULL
                        AND o.member_role IN ('holder', 'adult') AND o.can_manage_dependants AND ou.status = 'active' AND {$open}
                  )
            )
            SQL, [$personId]);
    }

    /**
     * The words of the parts that keep the data now: every blocker a module bound, then every table with data of the person
     * that nobody has built an eraser for (`unhandled_<table>`), so no data is lost or left behind in silence.
     *
     * @return list<string>
     */
    private function blockers(Person $person): array
    {
        $unhandled = array_map(fn (string $table): string => substr("unhandled_{$table}", 0, 63), $this->map->unhandledFor($person->id, $person->user_id));

        return array_values(array_unique([...$this->registry->blockersFor($person->id), ...$unhandled]));
    }

    /** The request came from a withdrawal of the required tick, and the person has given it again since. */
    private function isAcceptedAgain(DataRightsRequest $request): bool
    {
        return $request->getAttribute('origin') === 'consent_withdrawal' && $this->consent->stateOf($request->person_id, 'signup_required') === 'given';
    }

    private function restorableUntil(Person $person): ?CarbonImmutable
    {
        if ($person->deleted_at === null) {
            return null;
        }
        $until = CarbonImmutable::parse($person->deleted_at)->addDays($this->settings->int('accounts.dependant_restore_days'));

        return $until->greaterThan($this->clock->now()) ? $until : null;
    }

    private function exportIsOpen(string $personId): bool
    {
        return DB::table('export_jobs')->where('person_id', $personId)->where('kind', ExportJobs::KIND)
            ->where(fn ($job) => $job->whereIn('status', ['queued', 'running'])->orWhere(fn ($job) => $job->where('status', 'ready')
                ->where(fn ($link) => $link->whereNull('expires_at')->orWhere('expires_at', '>', $this->clock->now()->format('Y-m-d H:i:s.uP')))))
            ->exists();
    }

    /** A support move decides whose number it is; the other kind ends with the accept, which takes the session it needs. */
    private static function numberMoveIsOpen(string $userId): bool
    {
        return PhoneChangeRequest::query()->where('user_id', $userId)->where('method', 'support_check')->whereIn('status', ['pending', 'verified'])->exists();
    }
}
