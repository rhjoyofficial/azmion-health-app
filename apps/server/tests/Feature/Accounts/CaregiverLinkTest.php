<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 21 and 22: a caregiver link is an invitation with scopes, accepted by the caregiver, with an
 * optional end date. Step 1 adds the casts of the link's new columns (valid_until, ended_by); the invite, accept,
 * change and end Actions add their cases here.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('reads the end date of a link as a time and names who ended it', function (): void {
    $ender = FactorsFixtures::user(['PAT']);
    $link = CaregiverLink::factory()->active()->create(['valid_until' => CarbonImmutable::now()->addDays(30)]);
    $link->forceFill(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $ender->id])->save();
    $fresh = $link->refresh();

    expect($fresh->valid_until)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->valid_until->equalTo(CarbonImmutable::now()->addDays(30)))->toBeTrue()
        ->and($fresh->ended_by)->toBe($ender->id);
});

/** The invite form as the page posts it. */
function cgvForm(string $phone, array $change = []): array
{
    return array_replace(['phone' => $phone, 'confirmed' => true, 'scopes' => ['bookings', 'consults'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 1]], $change);
}

/** $user (step-up done) invites $caregiver for $person. @return array{0: AccountInvitation, 1: string} the invitation and its code */
function cgvInvite(User $user, Person $person, User $caregiver, array $change = []): array
{
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('post', "/app/people/{$person->id}/caregivers", cgvForm((string) $caregiver->phone_enc, $change), "/app/people/{$person->id}/caregivers/new")
        ->assertStatus(303)->assertRedirect("/app/people/{$person->id}/caregivers/new")->assertSessionHasNoErrors();
    [, $props] = PeopleFixtures::page("/app/people/{$person->id}/caregivers/new");

    return [AccountInvitation::query()->where('kind', 'caregiver')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail(), (string) $props['issuedCode']];
}

/** Invited and accepted. @return array{0: User, 1: Person, 2: User, 3: CaregiverLink} the patient, their person, the caregiver, the link */
function cgvLinked(array $change = []): array
{
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = cgvInvite($patient, $rahima, $caregiver, $change);
    PeopleFixtures::web($caregiver);
    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code], '/app/invitations')->assertSessionHasNoErrors();

    return [$patient, $rahima, $caregiver, CaregiverLink::query()->where('person_id', $rahima->id)->sole()];
}

/** @return list<string> the live scopes of a link, sorted */
function cgvScopes(CaregiverLink $link): array
{
    return AccessGrant::query()->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->orderBy('scope')->pluck('scope')->all();
}

function cgvHoldsCg(User $user): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)
        ->whereNull('user_roles.revoked_at')->where('roles.code', 'CG')->exists();
}

/** @return list<string> action per caregiver_link consent row of the person, oldest first */
function cgvConsents(Person $person): array
{
    return DB::table('consent_records')->where('person_id', $person->id)->where('context', 'caregiver_link')->orderBy('recorded_at')->orderBy('id')->pluck('action')->all();
}

it('opens the invite form with exactly the props of the contract', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    PeopleFixtures::web($patient);

    [$component, $props] = PeopleFixtures::page("/app/people/{$rahima->id}/caregivers/new");

    expect($component)->toBe('patient/account/caregiver-link')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['link'])->toBeNull()->and($props['issuedCode'])->toBeNull()
        ->and($props['document']['key'])->toBe('caregiver_link')
        ->and($props['endPresetsDays'])->toBe([30, 90, 365])
        ->and($props['scopesOffered'])->toBe(['bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'payments', 'act_for'])
        ->and($props['actions'])->toBe(['submit' => "/app/people/{$rahima->id}/caregivers", 'remove' => null, 'back' => '/app/caregivers']);
});

it('offers and takes recordings only while the setting is on', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient();
    PeopleFixtures::web($patient, stepUp: true);
    $form = cgvForm('01711000321', ['scopes' => ['recordings']]);
    expect(array_keys(PeopleFixtures::errors(PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", $form))))->toBe(['scopes'])
        ->and(AccountInvitation::query()->count())->toBe(0);

    // The system actor may not change a setting while a request is served; the one above is over.
    app()->instance('request', Request::create('/'));
    app(SettingsService::class)->asSystem()->set('caregiver.may_share_recordings', true, SettingScope::global(), 'Test');
    [, $props] = PeopleFixtures::page("/app/people/{$rahima->id}/caregivers/new");
    expect($props['scopesOffered'])->toContain('recordings');
    PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", $form)->assertSessionHasNoErrors();
    expect(AccountInvitation::query()->sole()->scopes)->toBe(['recordings']);
});

it('stores the invitation with its scopes and end date, the consent to share, one SMS', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');

    [$row, $code] = cgvInvite($patient, $rahima, $caregiver, ['scopes' => ['consults', 'bookings', 'consults']]);

    expect($row->only(['kind', 'person_id', 'family_group_id', 'invited_by', 'status']))
        ->toBe(['kind' => 'caregiver', 'person_id' => $rahima->id, 'family_group_id' => null, 'invited_by' => $patient->id, 'status' => 'pending'])
        ->and($row->scopes)->toBe(['bookings', 'consults'])
        ->and($row->link_valid_until->equalTo(CarbonImmutable::now()->addDays(30)))->toBeTrue()
        ->and($row->sms_sent_at)->not->toBeNull()
        ->and($code)->toMatch('/\A\d{6}\z/')
        ->and(cgvConsents($rahima))->toBe(['given'])
        ->and(CaregiverLink::query()->count())->toBe(0);
    $consent = DB::table('consent_records')->where('context', 'caregiver_link')->sole();
    expect([$consent->target_type, $consent->target_id, $consent->given_by_user_id])->toBe(['account_invitation', $row->id, $patient->id]);
    // The code was shown once.
    [, $props] = PeopleFixtures::page("/app/people/{$rahima->id}/caregivers/new");
    expect($props['issuedCode'])->toBeNull();
});

it('takes no end date as an end date of its own', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient();
    [$caregiver] = PeopleFixtures::patient('Nasrin');

    [$row] = cgvInvite($patient, $rahima, $caregiver, ['end_preset_days' => null]);

    expect($row->link_valid_until)->toBeNull();
});

it('refuses a wrong form on its field', function (array $change, string $field): void {
    [$patient, $rahima] = PeopleFixtures::patient();
    PeopleFixtures::web($patient, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", cgvForm('01711000321', $change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(AccountInvitation::query()->count())->toBe(0);
})->with([
    'not a mobile number' => [['phone' => '123'], 'phone'],
    'not confirmed' => [['confirmed' => false], 'confirmed'],
    'a scope off the list' => [['scopes' => ['manage']], 'scopes'],
    'the profile scope, which is never a tick' => [['scopes' => ['profile']], 'scopes'],
    'consent on behalf without the calls' => [['scopes' => ['bookings', 'consult_on_behalf']], 'scopes'],
    'scopes that are no list' => [['scopes' => 'bookings'], 'scopes'],
    'an end off the presets' => [['end_preset_days' => 31], 'end_preset_days'],
    'an old version of the text' => [['versions' => ['caregiver_link' => 7]], 'versions'],
]);

it('refuses before anything is written', function (string $case, string $code): void {
    if ($case === 'already a caregiver') {
        [$patient, $person, $caregiver] = cgvLinked();
        $phone = (string) $caregiver->phone_enc;
    } else {
        [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
        [$other, $karim] = PeopleFixtures::patient('Karim Ali');
        $group = PeopleFixtures::group($rahima);
        PeopleFixtures::adult($group, $karim);
        $person = $case === 'a co-manager' ? PeopleFixtures::dependant($group) : $rahima;
        $phone = (string) ($case === 'own number' ? $patient : $other)->phone_enc;
    }
    $before = AccountInvitation::query()->count();
    PeopleFixtures::web($patient, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/people/{$person->id}/caregivers", cgvForm($phone));

    expect(PeopleFixtures::errors($answer))->toBe(['phone' => __("accounts_errors.{$code}")])->and(AccountInvitation::query()->count())->toBe($before);
})->with([['own number', 'invite_self'], ['already a caregiver', 'already_linked'], ['a co-manager', 'already_manages']]);

it('needs a step-up and no cool-off to link a caregiver', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient();
    $url = "/app/people/{$rahima->id}/caregivers";
    PeopleFixtures::web($patient);
    PeopleFixtures::form('post', $url, cgvForm('01711000321'))->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $patient->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($patient, stepUp: true);
    PeopleFixtures::form('post', $url, cgvForm('01711000321'))->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect(AccountInvitation::query()->count())->toBe(0);
});

it('lets only the managing side link: not a caregiver, not an adult who only shares, not a stranger', function (): void {
    [, $rahima, $caregiver] = cgvLinked(['scopes' => ['bookings', 'act_for']]);
    [$sharer, $karim] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::adult(PeopleFixtures::group($rahima), $karim);
    PeopleFixtures::share($rahima, $sharer, ['profile', 'bookings']);
    [$stranger] = PeopleFixtures::patient('Stranger');
    $before = AccountInvitation::query()->count();

    foreach ([$caregiver, $sharer, $stranger] as $user) {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::visit("/app/people/{$rahima->id}/caregivers/new")->assertNotFound();
        PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", cgvForm('01711000321'))->assertNotFound();
    }
    expect(AccountInvitation::query()->count())->toBe($before);
});

it('opens the link on accept: the link, its grants, the role, the notice to the patient', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = cgvInvite($patient, $rahima, $caregiver, ['scopes' => ['bookings', 'act_for']]);
    PeopleFixtures::web($caregiver);
    [, $inbox] = PeopleFixtures::page('/app/invitations');
    expect($inbox['invitations'][0])->toMatchArray(['kind' => 'caregiver', 'documents' => [], 'turnsOnTwoStep' => true])
        ->and((string) json_encode($inbox))->not->toContain('Rahima');

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code], '/app/invitations')
        ->assertStatus(303)->assertRedirect('/app/caregivers')->assertSessionHasNoErrors();

    $link = CaregiverLink::query()->sole();
    expect($link->only(['person_id', 'caregiver_user_id', 'status', 'invited_by', 'ended_by']))
        ->toBe(['person_id' => $rahima->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'active', 'invited_by' => $patient->id, 'ended_by' => null])
        ->and($link->accepted_at->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($link->valid_until->equalTo($row->link_valid_until))->toBeTrue()
        ->and($link->getAttribute('invite_code_hash'))->toBe(bin2hex($row->invite_code_hash))
        ->and(cgvScopes($link))->toBe(['act_for', 'bookings', 'profile'])
        ->and(cgvHoldsCg($caregiver))->toBeTrue()
        ->and($row->refresh()->only(['status', 'accepted_user_id']))->toBe(['status' => 'accepted', 'accepted_user_id' => $caregiver->id]);
    $grant = AccessGrant::query()->where('scope', 'bookings')->sole();
    expect($grant->only(['source', 'caregiver_link_id', 'grantee_type', 'grantee_id']))
        ->toBe(['source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'grantee_type' => 'user', 'grantee_id' => $caregiver->id])
        ->and(CarbonImmutable::parse($grant->valid_until)->equalTo($link->valid_until))->toBeTrue();
    $notice = PeopleFixtures::notice('accounts.caregiver_link_active');
    expect($notice->user_id)->toBe($patient->id)->and($notice->body_enc)->toContain('Nasrin')->toContain('Rahima');
    PeopleFixtures::visit("/app/people/{$rahima->id}")->assertOk();
});

it('does not open a link whose basis is gone', function (string $how): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver, $nasrin] = PeopleFixtures::patient('Nasrin');
    $group = PeopleFixtures::group($rahima);
    // A second adult, so the inviter can be taken out: the database keeps no dependant without an adult.
    PeopleFixtures::adult($group, PeopleFixtures::patient('Karim Ali')[1]);
    $child = PeopleFixtures::dependant($group);
    [$row, $code] = cgvInvite($patient, $child, $caregiver, ['end_preset_days' => null]);
    match ($how) {
        'the person was removed' => DB::table('persons')->where('id', $child->id)->update(['deleted_at' => now()]),
        'the inviter no longer manages the person' => DB::table('family_members')->where('person_id', $rahima->id)->update(['left_at' => now()]),
        'the invitee manages the person now' => PeopleFixtures::adult($group, $nasrin),
    };
    PeopleFixtures::web($caregiver);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code]);

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.'.($how === 'the invitee manages the person now' ? 'already_manages' : 'invitation_ended'))])
        ->and(CaregiverLink::query()->count())->toBe(0)->and($row->refresh()->status)->toBe('pending');
})->with(['the person was removed', 'the inviter no longer manages the person', 'the invitee manages the person now']);

it('lists the links given, the waiting ones and the people cared for', function (): void {
    [$patient, $rahima, $caregiver, $link] = cgvLinked();
    [$second] = PeopleFixtures::patient('Second');
    [$waiting] = cgvInvite($patient, $rahima, $second, ['scopes' => ['payments']]);

    [$component, $props] = PeopleFixtures::page('/app/caregivers');
    expect($component)->toBe('patient/account/caregivers')->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['given'])->toHaveCount(1)
        ->and($props['given'][0])->toMatchArray(['linkId' => $link->id, 'caregiverName' => 'Nasrin', 'scopes' => ['bookings', 'consults'], 'url' => "/app/caregiver-links/{$link->id}"])
        ->and($props['pending'][0])->toMatchArray(['invitationId' => $waiting->id, 'scopes' => ['payments'], 'cancelUrl' => "/app/people/{$rahima->id}/caregiver-invitations/{$waiting->id}"])
        ->and($props['caringFor'])->toBe([])
        ->and(array_column($props['people'], 'inviteUrl'))->toBe(["/app/people/{$rahima->id}/caregivers/new"]);

    PeopleFixtures::form('delete', $props['pending'][0]['cancelUrl'], [], '/app/caregivers')->assertStatus(303)->assertSessionHasNoErrors();
    expect($waiting->refresh()->status)->toBe('cancelled');

    PeopleFixtures::web($caregiver);
    [$component, $props] = PeopleFixtures::page('/app/caregivers');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])->and($props['given'])->toBe([])
        ->and($props['caringFor'][0])->toMatchArray(['linkId' => $link->id, 'scopes' => ['bookings', 'consults'], 'personUrl' => "/app/people/{$rahima->id}"])
        ->and($props['caringFor'][0]['person']['name'])->toBe('Rahima Begum');
});

it('reads the list in the same number of queries for one link or three (no N+1)', function (): void {
    [$patient, $rahima] = cgvLinked();
    PeopleFixtures::web($patient);
    $count = function (): int {
        PeopleFixtures::visit('/app/caregivers')->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit('/app/caregivers')->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    foreach (['Second', 'Third'] as $name) {
        [$caregiver] = PeopleFixtures::patient($name);
        [$row, $code] = cgvInvite($patient, $rahima, $caregiver);
        PeopleFixtures::web($caregiver);
        PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code])->assertSessionHasNoErrors();
    }
    PeopleFixtures::web($patient);

    expect($count())->toBe($one);
});

it('shows the change form to the managing side only', function (): void {
    [$patient, $rahima, $caregiver, $link] = cgvLinked();
    PeopleFixtures::web($patient);

    [$component, $props] = PeopleFixtures::page("/app/caregiver-links/{$link->id}");

    expect($component)->toBe('patient/account/caregiver-link')->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['link'])->toMatchArray(['linkId' => $link->id, 'caregiverName' => 'Nasrin', 'scopes' => ['bookings', 'consults']])
        ->and($props['document'])->toBeNull()
        ->and($props['person']['personId'])->toBe($rahima->id)
        ->and($props['actions'])->toBe(['submit' => "/app/caregiver-links/{$link->id}", 'remove' => "/app/caregiver-links/{$link->id}", 'back' => '/app/caregivers']);
    [$stranger] = PeopleFixtures::patient('Stranger');
    foreach ([$caregiver, $stranger] as $user) {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::visit("/app/caregiver-links/{$link->id}")->assertNotFound();
        PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", ['scopes' => ['vault_all']])->assertStatus(303)->assertSessionHasErrors('form');
    }
    expect(cgvScopes($link))->toBe(['bookings', 'consults', 'profile']);
});

it('narrows a link without a step-up, at once', function (): void {
    [$patient, , $caregiver, $link] = cgvLinked();
    PeopleFixtures::web($patient);

    PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", ['scopes' => ['bookings']], '/app/caregivers')->assertStatus(303)->assertSessionHasNoErrors();

    expect(cgvScopes($link))->toBe(['bookings', 'profile'])
        ->and(AccessFixtures::audits('caregiver_link.changed'))->toHaveCount(1);
    $notice = PeopleFixtures::notice('accounts.caregiver_link_changed');
    expect($notice->user_id)->toBe($caregiver->id);
});

it('asks a step-up only to widen: a scope more, a later end, no end', function (array $change, bool $widens): void {
    [$patient, , , $link] = cgvLinked(['end_preset_days' => 90]);
    $before = $link->refresh()->valid_until;
    PeopleFixtures::web($patient);
    $form = $change + ['scopes' => ['bookings', 'consults']];

    $answer = PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", $form, '/app/caregivers');

    if (! $widens) {
        $answer->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing(AuthProblem::FLASH);

        return;
    }
    $answer->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    expect(cgvScopes($link))->toBe(['bookings', 'consults', 'profile'])->and($link->refresh()->valid_until->equalTo($before))->toBeTrue();
    PeopleFixtures::web($patient, stepUp: true);
    PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", $form, '/app/caregivers')->assertSessionHasNoErrors()->assertSessionMissing(AuthProblem::FLASH);
    // Every live grant of the link ends with the link.
    $ends = AccessGrant::query()->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->get()->map(fn (AccessGrant $row): ?string => $row->valid_until === null ? null : CarbonImmutable::parse($row->valid_until)->toIso8601String())->unique()->values()->all();
    expect($ends)->toBe([$link->refresh()->valid_until?->toIso8601String()]);
})->with([
    'the same again' => [[], false],
    'an earlier end' => [['end_preset_days' => 30], false],
    'a scope more' => [['scopes' => ['bookings', 'consults', 'payments']], true],
    'a later end' => [['end_preset_days' => 365], true],
    'no end' => [['end_preset_days' => null], true],
]);

it('ends a link at once from either side, and touches no other grant', function (string $side): void {
    [$patient, $rahima, $caregiver, $link] = cgvLinked();
    PeopleFixtures::adult(PeopleFixtures::group($rahima), Person::query()->where('user_id', $caregiver->id)->sole());
    PeopleFixtures::share($rahima, $caregiver, ['payments']);
    PeopleFixtures::web($side === 'patient' ? $patient : $caregiver);

    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}", [], '/app/caregivers')->assertStatus(303)->assertRedirect('/app/caregivers')->assertSessionHasNoErrors();

    $ender = $side === 'patient' ? $patient : $caregiver;
    expect($link->refresh()->only(['status', 'ended_by']))->toBe(['status' => 'revoked', 'ended_by' => $ender->id])
        ->and($link->revoked_at)->not->toBeNull()
        ->and(cgvScopes($link))->toBe([])
        ->and(AccessGrant::query()->where('source', 'family_share')->whereNull('revoked_at')->count())->toBe(1)
        ->and(cgvHoldsCg($caregiver))->toBeFalse()
        // The invitation's consent, the link's (decision 21: the target is the invitation, then the link), and its end.
        ->and(cgvConsents($rahima))->toBe(['given', 'given', 'withdrawn']);
    $notice = PeopleFixtures::notice('accounts.caregiver_link_ended');
    expect($notice->user_id)->toBe($side === 'patient' ? $caregiver->id : $patient->id);
    // Ended is ended: no second end, no change, no way in.
    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::web($patient, stepUp: true);
    PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", ['scopes' => ['bookings']])->assertStatus(303)->assertSessionHasErrors('form');
})->with(['patient', 'caregiver']);

// Both land on the list, away from the button that was pressed: the answer goes with them, and names nobody.
it('says on the list that the link was changed or removed, and nothing after a refusal', function (): void {
    [$patient, , , $link] = cgvLinked();
    $url = "/app/caregiver-links/{$link->id}";
    PeopleFixtures::web($patient);

    PeopleFixtures::form('put', $url, ['scopes' => ['nonsense']], $url)->assertSessionHasErrors()->assertSessionMissing('inertia.flash_data.toast');
    PeopleFixtures::form('put', $url, ['scopes' => ['bookings']], $url)->assertRedirect('/app/caregivers')
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'success', 'message' => Words::get('accounts.caregivers.toast.changed')]);
    PeopleFixtures::form('delete', $url, [], $url)->assertRedirect('/app/caregivers')
        ->assertSessionHas('inertia.flash_data.toast', ['type' => 'success', 'message' => Words::get('accounts.caregivers.toast.removed')]);
});

it('closes the record to the caregiver on the next request after the link ends', function (): void {
    [$patient, $rahima, $caregiver, $link] = cgvLinked();
    PeopleFixtures::web($caregiver);
    PeopleFixtures::visit("/app/people/{$rahima->id}")->assertOk();
    PeopleFixtures::web($patient);
    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303);

    PeopleFixtures::web($caregiver);
    PeopleFixtures::visit("/app/people/{$rahima->id}")->assertNotFound();
});

it('lets no stranger end a link', function (): void {
    [, , , $link] = cgvLinked();
    [$stranger] = PeopleFixtures::patient('Stranger');
    PeopleFixtures::web($stranger);

    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303)->assertSessionHasErrors('form');

    expect($link->refresh()->status)->toBe('active');
});

it('links, changes and ends from the app', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    $form = cgvForm((string) $caregiver->phone_enc);
    $url = "/api/v1/profiles/{$rahima->id}/caregiver-links";

    PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($patient))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($caregiver, stepUp: true))->assertNotFound();
    $sent = PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($patient, stepUp: true))->assertCreated();
    $id = PeopleFixtures::api('POST', "/api/v1/caregiver-links/{$sent->json('id')}/accept", ['code' => $sent->json('code')], PeopleFixtures::app($caregiver))->assertOk()->json('id');
    $link = CaregiverLink::query()->sole();
    expect($id)->toBe($link->id);

    PeopleFixtures::api('PATCH', "/api/v1/caregiver-links/{$id}", ['scopes' => ['vault_all']], PeopleFixtures::app($patient))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('PATCH', "/api/v1/caregiver-links/{$id}", ['scopes' => ['bookings']], PeopleFixtures::app($patient))->assertOk()->assertJsonPath('scopes', ['bookings']);
    PeopleFixtures::api('DELETE', "/api/v1/caregiver-links/{$id}", [], PeopleFixtures::app($caregiver))->assertNoContent();
    expect($link->refresh()->status)->toBe('revoked');
});

/* The recordings setting on and off each on its own, and an inviter who left through the real leave. */

it('offers and takes recordings once the setting is on', function (): void {
    app(SettingsService::class)->asSystem()->set('caregiver.may_share_recordings', true, SettingScope::global(), 'Test');
    [$patient, $rahima] = PeopleFixtures::patient();
    PeopleFixtures::web($patient, stepUp: true);

    [, $props] = PeopleFixtures::page("/app/people/{$rahima->id}/caregivers/new");
    PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", cgvForm('01711000321', ['scopes' => ['recordings']]))->assertSessionHasNoErrors();

    expect($props['scopesOffered'])->toContain('recordings')->and(AccountInvitation::query()->sole()->scopes)->toBe(['recordings']);
});

it('refuses recordings while the setting is off', function (): void {
    [$patient, $rahima] = PeopleFixtures::patient();
    PeopleFixtures::web($patient, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/people/{$rahima->id}/caregivers", cgvForm('01711000321', ['scopes' => ['recordings']]));

    expect(PeopleFixtures::errors($answer))->toBe(['scopes' => __('accounts_errors.scope_not_offered')])->and(AccountInvitation::query()->count())->toBe(0);
});

it('does not open a link for an inviter who left the family since', function (): void {
    [, $karim] = PeopleFixtures::patient('Karim Ali');
    [$inviter, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $rahima);
    $child = PeopleFixtures::dependant($group);
    [$row, $code] = cgvInvite($inviter, $child, $caregiver);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$member->id}")->assertSessionHasNoErrors();
    PeopleFixtures::web($caregiver);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code]);

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')])->and(CaregiverLink::query()->count())->toBe(0);
});

it('does not open a link whose end date came before the answer', function (): void {
    app(SettingsService::class)->asSystem()->set('caregiver.link_end_presets_days', [1, 30], SettingScope::global(), 'Test');
    [$patient, $rahima] = PeopleFixtures::patient('Rahima Begum');
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = cgvInvite($patient, $rahima, $caregiver, ['end_preset_days' => 1]);
    AccountInvitation::query()->whereKey($row->id)->update(['link_valid_until' => CarbonImmutable::now()]);
    PeopleFixtures::web($caregiver);

    [, $inbox] = PeopleFixtures::page('/app/invitations');
    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $code]);

    expect($inbox['invitations'])->toBe([])->and(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')])
        ->and(CaregiverLink::query()->count())->toBe(0);
});
