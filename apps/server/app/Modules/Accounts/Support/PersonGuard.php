<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditContext;
use App\Core\Auth\HelpedLogin;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * May this viewer do this to that person (plan-WP-08 decisions 3 and 4, review RW8A-SEC M3): PersonAccess names the
 * basis, a basis that is not the viewer's own also needs `accounts.acting_for.use`, and the audit context gets the role
 * the viewer acts in. BindPerson asks it for every route with `{person}`; a route that finds its person through a link or
 * a group asks it in its Action. No yes is a 404, never a 403.
 *
 * This is the door of the patient's side. A health worker with an open session is not of it: authorize() and basisOf() say no to them,
 * so every page and Action of a patient stays shut. What the worker may do asks authorizeHelper() (plan-WP-24 decision 23).
 *
 * Two written exceptions, which ask PersonAccess or the link alone: RestoreDependant (the last holder has lost the family
 * role with the removal it undoes), and a caregiver who ends their own link (giving access up needs no permission).
 */
final class PersonGuard
{
    public function __construct(
        private readonly PersonAccess $access,
        private readonly Families $families,
        private readonly AuditContext $audit,
        private readonly HelpedLogin $helped,
    ) {}

    /** The basis of the first of $scopes that says yes, or 404. */
    public function authorize(User $viewer, string $personId, Scope ...$scopes): PersonBasis
    {
        $basis = null;
        foreach ($scopes as $scope) {
            $basis ??= $this->access->basis($viewer, $personId, $scope) === PersonBasis::Assisted ? null : $this->access->allows($viewer, $personId, $scope);
        }
        if ($basis === null || ! self::holdsKey($viewer, $basis)) {
            throw new NotFoundHttpException;
        }
        // The role of whoever acts. A health worker does something for the login of the patient: they stay the worker.
        if ($this->helped->helperOf($viewer->id) !== null) {
            return $basis;
        }
        $this->audit->setActorRole(match ($basis) {
            PersonBasis::Own => 'PAT',
            PersonBasis::Caregiver => 'CG',
            PersonBasis::FamilyManager, PersonBasis::Shared => 'FAD',
            PersonBasis::Assisted => throw new LogicException('a health worker is not of the patient\'s side'),
        });

        return $basis;
    }

    /** May this health worker do this for the patient beside them, by the open session alone? Else 404. The audit rows name both. */
    public function authorizeHelper(User $worker, string $personId, Scope $scope): PersonBasis
    {
        if ($this->access->basis($worker, $personId, $scope) !== PersonBasis::Assisted || ! self::mayActForOthers($worker)) {
            throw new NotFoundHttpException;
        }
        $this->access->allows($worker, $personId, $scope);
        $this->audit->setActorRole('HW');

        return PersonBasis::Assisted;
    }

    /**
     * The same question about someone who is not the caller (the sender of an invitation, at its accept): the basis or
     * null, and nothing written into the audit context, which is the caller's.
     */
    public function basisOf(User $someone, string $personId, Scope $scope): ?PersonBasis
    {
        $basis = $this->access->basis($someone, $personId, $scope);

        return $basis !== null && $basis !== PersonBasis::Assisted && self::holdsKey($someone, $basis) ? $basis : null;
    }

    /** The question of authorizeHelper() as yes or no, about somebody who may not be the caller: a plain read, for the room of a call. */
    public function isHelper(User $worker, string $personId): bool
    {
        return $this->access->basis($worker, $personId, Scope::Bookings) === PersonBasis::Assisted && self::mayActForOthers($worker);
    }

    private static function holdsKey(User $user, PersonBasis $basis): bool
    {
        return $basis === PersonBasis::Own || self::mayActForOthers($user);
    }

    /** What every basis but the own one needs besides; a list that shows links to people asks it too (PeopleLists::openable). */
    public static function mayActForOthers(User $user): bool
    {
        return Gate::forUser($user)->allows(AccountPermissions::ACTING_FOR);
    }

    /**
     * Locks the family that manages this person, then the person (the lock order of Families), and forgets every answer
     * given before: whoever asks next reads what is true until this transaction ends. An Action that gives access away asks
     * once before it, for the quick 404, and once after it: the manager may have been removed in between (review L6).
     */
    public function lock(string $personId): Person
    {
        $groups = FamilyMember::query()->where('person_id', $personId)->where('member_role', 'dependant')->whereNull('left_at')
            ->orderBy('family_group_id')->pluck('family_group_id');
        foreach ($groups as $groupId) {
            $this->families->lock((string) $groupId);
        }
        $person = Person::query()->whereKey($personId)->lockForUpdate()->firstOrFail();
        $this->access->forget();

        return $person;
    }

    /**
     * lock(), and the person's row is written too, without a change (plan-WP-12, "Lock order"). For whoever decides by rows that
     * hang on the person and that another login may write at the same moment, as a second booking at the same time: a row that is
     * only locked does not stop the later one at REPEATABLE READ, it would go on with what it read before.
     */
    public function hold(string $personId): Person
    {
        $person = $this->lock($personId);
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);

        return $person;
    }

    /** The caregiver of a link gives it up: the audit rows name the caregiver role and the person, also a removed one. */
    public function asCaregiverOf(string $personId): void
    {
        $this->audit->setActorRole('CG')->setActingForPersonId($personId);
    }
}
