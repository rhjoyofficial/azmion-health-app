<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * Two lists that name somebody who is no longer there (plan-WP-08 decisions 14, 22, 49; left over from group A): the
 * people a caregiver cared for who were removed from their family, and the invitations of an account that is locked or
 * closed.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A caregiver of Tuni, whose family then removed her. @return array{0: User, 1: CaregiverLink, 2: Person} */
function eplRemoved(string $relationship = 'daughter'): array
{
    [$holder, $holderPerson] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holderPerson);
    $tuni = PeopleFixtures::dependant($group, 'Tuni', relationship: $relationship);
    $caregiver = ActingFor::asCaregiver($tuni, ['bookings', 'prescriptions', 'act_for']);
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$tuni->id}")->assertStatus(303)->assertSessionHasNoErrors();

    return [$caregiver, CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole(), $tuni->refresh()];
}

it('shows a caregiver the link to a removed person with the relation and the end action only', function (): void {
    [$caregiver, $link, $tuni] = eplRemoved();
    expect($tuni->deleted_at)->not->toBeNull()->and($link->status)->toBe('active');
    PeopleFixtures::web($caregiver);

    [$component, $props] = PeopleFixtures::page('/app/caregivers');

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['caringFor'])->toBe([])
        ->and($props['formerCaringFor'])->toBe([['linkId' => $link->id, 'relationship' => 'daughter', 'removeUrl' => "/app/caregiver-links/{$link->id}"]])
        ->and((string) json_encode($props))->not->toContain('Tuni')->not->toContain($tuni->id)->not->toContain('prescriptions');
});

it('takes the row away when the caregiver ends the link, and when the person comes back', function (string $how): void {
    [$caregiver, $link, $tuni] = eplRemoved();
    PeopleFixtures::web($caregiver);

    if ($how === 'ended') {
        [, $props] = PeopleFixtures::page('/app/caregivers');
        PeopleFixtures::form('delete', $props['formerCaringFor'][0]['removeUrl'], [], '/app/caregivers')->assertStatus(303)->assertSessionHasNoErrors();
        expect($link->refresh()->status)->toBe('revoked')->and($link->ended_by)->toBe($caregiver->id);
    } else {
        DB::table('family_members')->where('person_id', $tuni->id)->update(['left_at' => null]);
        DB::table('persons')->where('id', $tuni->id)->update(['deleted_at' => null]);
    }

    [, $props] = PeopleFixtures::page('/app/caregivers');
    expect($props['formerCaringFor'])->toBe([])
        ->and(array_column($props['caringFor'], 'linkId'))->toBe($how === 'ended' ? [] : [$link->id]);
})->with(['ended', 'restored']);

it('shows no row for an erased person, for an ended link or to anybody else', function (string $case): void {
    [$caregiver, $link, $tuni] = eplRemoved();
    $viewer = $case === 'somebody else' ? PeopleFixtures::patient('Stranger')[0] : $caregiver;
    match ($case) {
        'erased' => DB::table('persons')->where('id', $tuni->id)->update(['erased_at' => CarbonImmutable::now()]),
        'ended' => DB::table('caregiver_links')->where('id', $link->id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $caregiver->id]),
        'past its end date' => DB::table('caregiver_links')->where('id', $link->id)->update(['valid_until' => CarbonImmutable::now()->addDay()]),
        'somebody else' => null,
    };
    if ($case === 'past its end date') {
        $this->clock->advance('2 days');
    }
    PeopleFixtures::web($viewer);

    [, $props] = PeopleFixtures::page('/app/caregivers');

    expect($props['formerCaringFor'])->toBe([])->and($props['caringFor'])->toBe([]);
})->with(['erased', 'ended', 'past its end date', 'somebody else']);

it('leaves out an invitation whose sender is locked or closed, and shows it again when the account is back', function (string $status): void {
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    [$salma] = PeopleFixtures::patient('Salma Ali');
    [$rafiq, $rafiqP] = PeopleFixtures::patient('Rafiq Ali');
    $invite = fn (User $by, Person $person): AccountInvitation => AccountInvitation::factory()->create([
        'kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'],
        'phone_hash' => $salma->phone_hash, 'phone_last3' => substr((string) $salma->phone_enc, -3), 'invited_by' => $by->id,
    ]);
    $gone = $invite($karim, $karimP);
    $stays = $invite($rafiq, $rafiqP);
    PeopleFixtures::web($salma);
    $listed = fn (): array => array_column(PeopleFixtures::page('/app/invitations')[1]['invitations'], 'invitationId');
    expect($listed())->toEqualCanonicalizing([$gone->id, $stays->id]);

    DB::table('users')->where('id', $karim->id)->update(['status' => $status, ...($status === 'closed' ? ['closed_at' => CarbonImmutable::now()] : [])]);
    expect($listed())->toBe([$stays->id])->and($gone->refresh()->status)->toBe('pending');

    if ($status === 'locked') {
        DB::table('users')->where('id', $karim->id)->update(['status' => 'active']);
        expect($listed())->toEqualCanonicalizing([$gone->id, $stays->id]);
    }
})->with(['locked', 'closed']);
