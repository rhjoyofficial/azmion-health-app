<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, L1 and M3: which role the audit row of a family or caregiver write names, and that every
 * route which acts for another person asks `accounts.acting_for.use` (plan-WP-08 decisions 4 and 19).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A holder with a dependant who is also the caregiver of someone outside the family. @return array{0: User, 1: FamilyGroup, 2: Person} */
function srrHolderAndCaregiver(): array
{
    [, $aunt] = PeopleFixtures::patient('Old Aunt');
    $user = ActingFor::asCaregiver($aunt, ['bookings']);
    $person = Person::query()->where('user_id', $user->id)->sole();
    $group = PeopleFixtures::group($person);

    return [$user, $group, PeopleFixtures::dependant($group)];
}

/** The role on the only audit row of an action. */
function srrRole(string $action): ?string
{
    $rows = AccessFixtures::audits($action);
    expect($rows)->toHaveCount(1);

    return $rows[0]->actor_role;
}

it('names FAD on a family write of a holder who is also a caregiver', function (string $side): void {
    [$user, $group, $child] = srrHolderAndCaregiver();
    $invite = ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse'];

    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", $invite)->assertSessionHasNoErrors();
        PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertSessionHasNoErrors();
    } else {
        $headers = PeopleFixtures::app($user, stepUp: true);
        PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/invitations", $invite, $headers)->assertCreated();
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$child->id}", [], $headers)->assertNoContent();
    }

    expect(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBeGreaterThanOrEqual(2)
        ->and(srrRole('invitation.created'))->toBe('FAD')
        ->and(srrRole('dependant.removed'))->toBe('FAD');
})->with(['web', 'app']);
