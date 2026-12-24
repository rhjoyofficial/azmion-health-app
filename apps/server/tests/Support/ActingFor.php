<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * The shared helper of plan-WP-08 decision 19 for every later work package: "as a caregiver with this scope, this
 * write route leaves the audit column acting_for_person_id set; without the scope it answers 404". It builds the
 * relation through the real writers (GrantAccess, SyncPatientSideRoles), so a test meets the same rows a patient
 * would make. Call AccessFixtures::boot() (or FlowsFixtures::boot()) first: the logins need the seeded roles.
 */
final class ActingFor
{
    /**
     * A patient login that is an active caregiver of $person with exactly these scopes (plus `profile`, which comes
     * with every link, decision 21); it holds CG.
     *
     * @param  list<string>  $scopes  Scope values, for example ['bookings', 'payments']
     */
    public static function asCaregiver(Person $person, array $scopes): User
    {
        $caregiver = self::patient();
        $link = CaregiverLink::factory()->active()->create([
            'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id,
            'invited_by' => $person->user_id ?? $caregiver->id, 'accepted_at' => CarbonImmutable::now(),
        ]);
        $actor = $person->user_id === null ? $caregiver : User::query()->findOrFail($person->user_id);
        foreach (array_values(array_unique(['profile', ...$scopes])) as $scope) {
            app(GrantAccess::class)->handle($actor, $person->id, 'caregiver_link', 'user', $caregiver->id, Scope::from($scope), $link->id);
        }
        app(SyncPatientSideRoles::class)->handle($caregiver);

        return $caregiver->refresh();
    }

    /**
     * A patient login that manages the dependant $dependant: a managing adult of the dependant's active group, or the
     * holder of a new group the dependant joins when it has none. It holds FAD.
     */
    public static function asFamilyManager(Person $dependant): User
    {
        if ($dependant->user_id !== null) {
            throw new LogicException('a family manager manages a dependant (a person without a login)');
        }
        $manager = self::patient();
        $managerPerson = Person::query()->where('user_id', $manager->id)->firstOrFail();
        $groupId = DB::table('family_members')->where('person_id', $dependant->id)->where('member_role', 'dependant')
            ->whereNull('left_at')->value('family_group_id');

        if ($groupId === null) {
            $group = FamilyGroup::factory()->create();
            FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $managerPerson->id]);
            FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $dependant->id]);
        } else {
            FamilyMember::factory()->adult()->create(['family_group_id' => $groupId, 'person_id' => $managerPerson->id]);
        }
        app(SyncPatientSideRoles::class)->handle($manager);

        return $manager->refresh();
    }

    /** The newest audit row (of $action when given) carries $personId as acting_for_person_id. */
    public static function assertAuditedActingFor(string $personId, ?string $action = null): void
    {
        $row = DB::table('audit_logs')
            ->when($action !== null, fn ($query) => $query->where('action', $action))
            ->orderByDesc('occurred_at')->orderByDesc('id')->first();

        Assert::assertNotNull($row, 'no audit row'.($action === null ? '' : " for {$action}"));
        Assert::assertSame(strtolower($personId), $row->acting_for_person_id, 'the audit row does not carry acting_for_person_id');
    }

    private static function patient(): User
    {
        $user = FactorsFixtures::user(['PAT']);
        Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id]);

        return $user;
    }
}
