<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8AF2, finding 3: an adult who leaves a family, or is taken out of it, no longer manages its people. The caregiver
 * invitations they have sent for those people end with the membership. Before, such a row only slept: it stood in the way of
 * the holder who asks the same caregiver, and it opened the record again when the adult came back.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Karim (holder), Salma (adult) and a child; Rafiq outside. @return array{0: FamilyGroup, 1: User, 2: User, 3: Person, 4: FamilyMember, 5: Person, 6: User} */
function reiFamily(): array
{
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$adult, $salma] = PeopleFixtures::patient('Salma');
    [$carer] = PeopleFixtures::patient('Rafiq');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $salma);

    return [$group, $holder, $adult, $salma, $member, PeopleFixtures::dependant($group), $carer];
}

/** $by asks $carer to care for $for. @return array{0: AccountInvitation, 1: string} the row and its code */
function reiInvite(User $by, Person $for, User $carer): array
{
    $sent = PeopleFixtures::api('POST', "/api/v1/profiles/{$for->id}/caregiver-links",
        ['phone' => $carer->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]],
        PeopleFixtures::app($by, stepUp: true))->assertCreated()->json();

    return [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
}

function reiAccept(User $carer, AccountInvitation $row, string $code): TestResponse
{
    return PeopleFixtures::api('POST', "/api/v1/caregiver-links/{$row->id}/accept", ['code' => $code], PeopleFixtures::app($carer));
}

/** $by ends the membership: their own (they leave) or, as the holder, somebody else's. */
function reiEnd(User $by, FamilyGroup $group, FamilyMember $member, string $side): void
{
    if ($side === 'web') {
        PeopleFixtures::web($by);
        PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
    } else {
        PeopleFixtures::api('DELETE', "/api/v1/families/{$group->id}/members/{$member->id}", [], PeopleFixtures::app($by))->assertNoContent();
    }
    expect($member->refresh()->left_at)->not->toBeNull();
}

it('ends the caregiver invitation of an adult with their membership, also for the day they come back', function (string $way, string $side): void {
    [$group, $holder, $adult, $salma, $member, $child, $carer] = reiFamily();
    [$row, $code] = reiInvite($adult, $child, $carer);

    reiEnd($way === 'leaves' ? $adult : $holder, $group, $member, $side);

    expect($row->refresh()->status)->toBe('cancelled')
        ->and(array_map(fn (object $audit): array => [$audit->subject_id, $audit->reason], AccessFixtures::audits('invitation.cancelled')))->toBe([[$row->id, 'right_ended']]);

    // Salma is back and manages the child again: the old code stays dead.
    PeopleFixtures::adult($group, $salma);
    app(PermissionSet::class)->flush();
    reiAccept($carer, $row, $code)->assertConflict()->assertJsonPath('code', 'invitation_ended');
    expect(CaregiverLink::query()->count())->toBe(0);
})->with(['leaves', 'is removed'])->with(['web', 'app']);

it('lets the holder ask the same caregiver at once', function (): void {
    [$group, $holder, $adult, , $member, $child, $carer] = reiFamily();
    [$old] = reiInvite($adult, $child, $carer);
    reiEnd($holder, $group, $member, 'app');

    [$row, $code] = reiInvite($holder, $child, $carer);
    reiAccept($carer, $row, $code)->assertOk();

    expect([$old->refresh()->status, $row->refresh()->status])->toBe(['cancelled', 'accepted']);
});

it('keeps every invitation whose sender still has the right, and what the leaver has received', function (string $way): void {
    [$group, $holder, $adult, $salma, $member, $child, $carer] = reiFamily();
    [$second] = PeopleFixtures::patient('Nasrin');
    $elsewhere = PeopleFixtures::dependant(PeopleFixtures::group($salma), 'Rumi');
    [$ended] = reiInvite($adult, $child, $carer);
    $kept = [
        'for the leaver' => reiInvite($adult, $salma, $carer)[0],
        'for a child of the family of their own' => reiInvite($adult, $elsewhere, $carer)[0],
        'sent by the holder' => reiInvite($holder, $child, $second)[0],
        'received by the leaver' => reiInvite($second, Person::query()->where('user_id', $second->id)->sole(), $adult)[0],
    ];

    reiEnd($way === 'leaves' ? $adult : $holder, $group, $member, 'app');

    expect(array_map(fn (AccountInvitation $row): string => $row->refresh()->status, $kept))->toBe(array_fill_keys(array_keys($kept), 'pending'))
        ->and($ended->refresh()->status)->toBe('cancelled')
        ->and(AccessFixtures::audits('invitation.cancelled'))->toHaveCount(1);
})->with(['leaves', 'is removed']);
