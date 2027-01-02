<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditContext;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shared rules of a data-rights request (plan-WP-08 decisions 29 and 49): who may ask or cancel for a person, whether
 * the one who asked still may, the locks every writer takes first, and the notice to the one who asked.
 */
final class DataRequests
{
    /** Every login may ask for its own data ("O"); the record rule is PersonAccess. */
    public const string ASK = 'accounts.data_rights.request_own';

    /** Operations work the queue (AD-23); DOC and ML only what is assigned to them. */
    public const string PROCESS = 'accounts.data_rights.process';

    public const array TYPES = ['export', 'correction', 'deletion'];

    /** Accepting a deletion and undoing the accept: admins only (CR-28, decision 40; DataRightsRequestPolicy asks the role too). */
    public const string ACCEPT_DELETION = 'accounts.deletion.accept';

    public const array OPEN = ['received', 'in_progress', 'waiting_patient'];

    /** Open, or accepted and waiting for its date: a person with a deletion in one of these gets no second one (CR-28). */
    public const array LIVE = [...self::OPEN, 'switched_off'];

    /** Origin of a deletion that has to be done once more after the database came back from a copy (EraseAgain). Nobody asked for it, and nobody can keep the record. */
    public const string RESTORE = 'restore';

    /** One open request per person for these types (the partial unique index of migration 003060). */
    public const array ONE_OPEN = ['export', 'deletion'];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PersonAccess $access,
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly AuditContext $audit,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * Who may ask for this person: the person or a family manager (Scope::Manage through PersonGuard, never a caregiver).
     * An export, its cancel and its download also for a dependant removed inside the restore window (decision 49): that
     * one asks PersonAccess alone, as RestoreDependant does, because the removal may have taken the manager's last
     * dependant and with it the role that holds `accounts.acting_for.use`. Anyone else: 404.
     */
    public function authorize(User $actor, string $personId, string $type): PersonBasis
    {
        if ($type === 'export' && $this->access->basis($actor, $personId, Scope::RemovedRecord) !== null) {
            $basis = $this->access->authorize($actor, $personId, Scope::RemovedRecord);
            $this->audit->setActorRole('FAD');

            return $basis;
        }

        return $this->guard->authorize($actor, $personId, Scope::Manage);
    }

    /**
     * Who may take the file of this export: whoever may ask for one, and for the export operations opened for a removed
     * dependant the managers of the group they were removed from (review RW8D1, H1). That door leads to this one request.
     */
    public function authorizeExport(User $actor, DataRightsRequest $request): PersonBasis
    {
        return $this->openedForFamily($request) && $this->former->manages($actor, $request->person_id)
            ? $this->asFormerManager($request->person_id)
            : $this->authorize($actor, $request->person_id, 'export');
    }

    /**
     * Who may list the requests of one person: as authorize() for an export, and the former managers once there is an export
     * for them. While a dependant is switched off (CR-28, decision 3) whoever may keep the record: the list then holds the
     * accepted deletion alone (DataRightsLists::requestsOf).
     */
    public function authorizeList(User $actor, string $personId): PersonBasis
    {
        if ($this->access->basis($actor, $personId, Scope::SwitchedOffRecord) !== null) {
            return $this->guard->authorize($actor, $personId, Scope::SwitchedOffRecord);
        }
        $forFamily = $this->access->basis($actor, $personId, Scope::RemovedRecord) === null && $this->former->manages($actor, $personId)
            && DataRightsRequest::query()->where('person_id', $personId)->where('type', 'export')->where('origin', 'operations')->exists();

        return $forFamily ? $this->asFormerManager($personId) : $this->authorize($actor, $personId, 'export');
    }

    /**
     * Who hears that this export is ready: everybody who may take it (review RW8D1, L4), so a second manager who asked while
     * it was being made hears it too. Never the staff account that opened one: it may not take the file.
     *
     * @return list<User>
     */
    public function readersOf(DataRightsRequest $request): array
    {
        return $this->openedForFamily($request)
            ? $this->former->managersOf($request->person_id)
            : $this->mayAsk(Person::query()->findOrFail($request->person_id), 'export');
    }

    /**
     * Who may ask for this person now, with an active login: the person, or every live manager; for the export of a dependant
     * removed inside the restore window, the managers it was removed from.
     *
     * @return list<User>
     */
    public function mayAsk(Person $person, string $type): array
    {
        if ($person->erased_at !== null) {
            return [];
        }
        if ($person->deleted_at === null) {
            return array_values(array_filter($this->families->managersOf($person), fn (User $user): bool => $user->status === 'active'));
        }

        return $type !== 'export' ? [] : array_values(array_filter($this->former->managersOf($person->id),
            fn (User $user): bool => $this->access->basis($user, $person->id, Scope::RemovedRecord) !== null));
    }

    private function openedForFamily(DataRightsRequest $request): bool
    {
        return $request->type === 'export' && $request->getAttribute('origin') === 'operations';
    }

    /** What a former manager does is done in the family role for that person, and the audit rows say so. */
    private function asFormerManager(string $personId): PersonBasis
    {
        $this->audit->setActorRole('FAD')->setActingForPersonId($personId);

        return PersonBasis::FamilyManager;
    }

    /**
     * May the one who asked still ask for this today: the right this type is asked with, by plain reads that write nothing
     * into the audit context (decisions after review RW8D1). Ask it after lockPerson(), so the answer is true until the
     * transaction ends. What operations opened stands on the state of the record, not on the staff account that opened it.
     *
     * An asker who is switched off (CR-28) may come back and find everything as it was, so an open request of theirs waits
     * (review RW8F1, M2) as long as an open login would give them the right.
     *
     * While the PERSON is switched off nobody holds Manage. Whoever asked for that deletion keeps the right when it is their
     * own closed login, when they are a manager who could keep the record now, and when they are such a manager but switched
     * off themself: the ones who are left can press Keep (that there is somebody is DeletionChecks' `no_manager`).
     */
    public function askerRight(DataRightsRequest $request): AskerRight
    {
        if ($request->getAttribute('origin') === 'operations') {
            return $this->isRemovedPastWindow(Person::query()->findOrFail($request->person_id)) ? AskerRight::Holds : AskerRight::Lost;
        }
        if ($request->getAttribute('origin') === self::RESTORE) {
            return AskerRight::Holds;
        }
        $asker = User::query()->find($request->requested_by);
        if ($request->type === 'deletion' && $request->status === 'switched_off') {
            return $this->rightWhileOff($request, $asker);
        }
        if ($asker === null || ! in_array($asker->status, ['active', 'locked', 'closed'], true)) {
            return AskerRight::Lost;
        }
        if ($asker->status === 'closed') {
            return $this->wouldHold($request, $asker) ? AskerRight::Paused : AskerRight::Lost;
        }
        $may = ($request->type === 'export' && $this->access->basis($asker, $request->person_id, Scope::RemovedRecord) !== null)
            || $this->guard->basisOf($asker, $request->person_id, Scope::Manage) !== null;

        return match (true) {
            ! $may => AskerRight::Lost,
            $asker->status === 'locked' => AskerRight::Paused,
            default => AskerRight::Holds,
        };
    }

    private function rightWhileOff(DataRightsRequest $request, ?User $asker): AskerRight
    {
        if ($asker === null) {
            return AskerRight::Lost;
        }
        if (Person::query()->whereKey($request->person_id)->where('user_id', $asker->id)->whereNull('deleted_at')->exists()) {
            return match ($asker->status) {
                'closed' => AskerRight::Holds,
                'locked' => AskerRight::Paused,
                default => AskerRight::Lost,
            };
        }

        $still = $asker->status === 'closed' ? $this->families->managesInRows($asker, $request->person_id)
            : $this->guard->basisOf($asker, $request->person_id, Scope::SwitchedOffRecord) !== null;

        return $still ? AskerRight::Holds : AskerRight::Lost;
    }

    /** The right to ask of a switched-off login, by the rows alone: PersonAccess gives nobody a basis who cannot sign in. */
    private function wouldHold(DataRightsRequest $request, User $asker): bool
    {
        $person = Person::query()->findOrFail($request->person_id);
        if ($person->erased_at !== null) {
            return false;
        }
        if ($person->deleted_at !== null) {
            return $request->type === 'export' && ! $this->isRemovedPastWindow($person) && $this->former->manages($asker, $person->id);
        }

        return $person->user_id === $asker->id || $this->families->managesInRows($asker, $person->id);
    }

    /** Why a request is paused (AskerRight::Paused): the asker is switched off, else their login is locked. */
    public function askerIsSwitchedOff(DataRightsRequest $request): bool
    {
        return User::query()->whereKey($request->requested_by)->where('status', 'closed')->exists();
    }

    /** A dependant removed longer ago than the restore window, neither brought back nor erased: only operations open a request for them (decision 49). */
    public function isRemovedPastWindow(Person $person): bool
    {
        return $person->user_id === null && $person->erased_at === null && $person->deleted_at !== null
            && ! CarbonImmutable::parse($person->deleted_at)->addDays($this->settings->int('accounts.dependant_restore_days'))->greaterThan($this->clock->now());
    }

    /**
     * The locks of whoever writes a request without switching anybody off or on (decision 29): the family groups the person
     * is or was a DEPENDANT of, in id order, then the no-op UPDATE of `persons` that an erasure takes first. So a request, a
     * cancel, a step of operations and whoever leaves that family never interleave for one person. What was read before is
     * forgotten. It does NOT hold the families of an adult: accept, undo, keep and the run take DeletionLocks (decision 33),
     * which locks every live family of the person before anybody asks who is left with a dependant (review RW8F0, M3).
     *
     * @param  bool  $withFamilies  also every live family they are in as an adult: a new birth date is asked against the others
     */
    public function lockPerson(string $personId, bool $withFamilies = false): Person
    {
        $groups = Str::isUuid($personId) ? FamilyMember::query()->where('person_id', $personId)
            ->where(fn (Builder $query) => $query->where('member_role', 'dependant')->when($withFamilies, fn (Builder $live) => $live->orWhereNull('left_at')))
            ->distinct()->orderBy('family_group_id')->pluck('family_group_id') : [];
        foreach ($groups as $groupId) {
            $this->families->lock((string) $groupId);
        }
        if (! Str::isUuid($personId) || DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]) === 0) {
            throw new NotFoundHttpException;
        }
        $this->access->forget();

        return Person::query()->findOrFail($personId);
    }

    public function find(string $requestId): DataRightsRequest
    {
        return Str::isUuid($requestId)
            ? DataRightsRequest::query()->findOrFail(strtolower($requestId))
            : throw new NotFoundHttpException;
    }

    /** A request the actor may see and cancel: found only through its person (404 otherwise). */
    public function findFor(User $actor, string $requestId): DataRightsRequest
    {
        $request = $this->find($requestId);
        $this->authorize($actor, $request->person_id, $request->type);

        return $request;
    }

    /**
     * The active operations staff (holders of OPS, not revoked): who is told when an export fails (decision 30).
     *
     * @return list<User>
     */
    public static function operations(): array
    {
        return array_values(User::query()->where('status', 'active')
            ->whereIn('id', DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', 'OPS')->whereNull('user_roles.revoked_at')->select('user_roles.user_id'))
            ->orderBy('id')->get()->all());
    }

    /** Tells the patient-side account that asked, unless it made the change itself. Names nobody (decision 42). */
    public function tellRequester(DataRightsRequest $request, ?User $by): void
    {
        if ($by !== null && $request->requested_by === $by->id) {
            return;
        }
        $requester = User::query()->find($request->requested_by);
        if ($requester !== null && $requester->account_kind === 'patient') {
            AccountNotices::sendAfterCommit($requester, 'accounts.data_request_updated', personId: $request->person_id);
        }
    }
}
