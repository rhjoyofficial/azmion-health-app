<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shared rules of a data-rights request (plan-WP-08 decisions 29 and 49): who may ask or cancel for a person, the
 * person row lock every writer takes first, and the notice to the one who asked.
 */
final class DataRequests
{
    /** Every login may ask for its own data ("O"); the record rule is PersonAccess. */
    public const string ASK = 'accounts.data_rights.request_own';

    /** Operations work the queue (AD-23); DOC and ML only what is assigned to them. */
    public const string PROCESS = 'accounts.data_rights.process';

    public const array TYPES = ['export', 'correction', 'deletion'];

    public const array OPEN = ['received', 'in_progress', 'waiting_patient'];

    /** One open request per person for these types (the partial unique index of migration 003060). */
    public const array ONE_OPEN = ['export', 'deletion'];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PersonAccess $access,
        private readonly FormerFamily $former,
        private readonly AuditContext $audit,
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

    /** Who may list the requests of one person: as authorize() for an export, and the former managers once there is an export for them. */
    public function authorizeList(User $actor, string $personId): PersonBasis
    {
        $forFamily = $this->access->basis($actor, $personId, Scope::RemovedRecord) === null && $this->former->manages($actor, $personId)
            && DataRightsRequest::query()->where('person_id', $personId)->where('type', 'export')->where('origin', 'operations')->exists();

        return $forFamily ? $this->asFormerManager($personId) : $this->authorize($actor, $personId, 'export');
    }

    /**
     * Who hears that this export is ready. Never the staff account that opened one: it may not take the file.
     *
     * @return list<User>
     */
    public function readersOf(DataRightsRequest $request): array
    {
        return $this->openedForFamily($request)
            ? $this->former->managersOf($request->person_id)
            : array_values(User::query()->whereKey($request->requested_by)->where('account_kind', 'patient')->get()->all());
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
     * The person row lock (decision 29): the no-op UPDATE of `persons` that an erasure takes first, so a request, a
     * cancel, a move by operations and a deletion run never interleave for one person. What was read before is forgotten.
     */
    public function lockPerson(string $personId): Person
    {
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
