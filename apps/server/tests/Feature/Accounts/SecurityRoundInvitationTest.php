<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, what an invitation promises: the text the patient saw (M2), only the scopes on offer at the
 * accept (L4), nothing from an account that is locked (L14).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The invite form with the version of the text the page showed. @param array<string, mixed> $change @return array<string, mixed> */
function sriForm(string $phone, array $change = []): array
{
    return array_replace([
        'phone' => $phone, 'confirmed' => true, 'scopes' => ['bookings', 'consults'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2],
    ], $change);
}

/** $user invites $to as a caregiver of $person from the app. @param list<string> $scopes @return array{0: AccountInvitation, 1: string} */
function sriCaregiver(User $user, Person $person, User $to, array $scopes = ['bookings', 'consults']): array
{
    $sent = PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/caregiver-links", sriForm((string) $to->phone_enc, ['scopes' => $scopes]), PeopleFixtures::app($user, stepUp: true))
        ->assertCreated()->json();

    return [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
}

it('refuses a caregiver invitation that does not name the version of the text it showed', function (string $side, mixed $versions): void {
    [$user, $person] = PeopleFixtures::patient();
    $form = sriForm('01711000321', ['versions' => $versions]);
    if ($versions === null) {
        unset($form['versions']);
    }

    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        $answer = PeopleFixtures::form('post', "/app/people/{$person->id}/caregivers", $form);
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['versions']);
    } else {
        $answer = PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/caregiver-links", $form, PeopleFixtures::app($user, stepUp: true));
        expect($answer->getStatusCode())->toBeIn([409, 422])->and($answer->json('code'))->toBeIn(['validation_failed', 'consent_text_changed']);
    }

    expect(AccountInvitation::query()->count())->toBe(0)->and(ConsentRecord::query()->where('context', 'caregiver_link')->count())->toBe(0);
})->with(['web', 'app'])->with([
    'missing' => [null],
    'empty' => [[]],
    'of another text only' => [['family_membership' => 1]],
    'an old one' => [['caregiver_link' => 7]],
]);

it('writes the consent to share a second time at the accept, for the link: same text, same giver (decision 21)', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($holder));
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = sriCaregiver($user, $child, $caregiver);
    $first = ConsentRecord::query()->where('target_type', 'account_invitation')->where('target_id', $row->id)->sole();
    // The text changes between the invitation and the accept: the consent stays on the one that was read.
    $document = DB::table('consent_documents')->where('id', $first->consent_document_id)->first();
    DB::table('consent_documents')->where('key', 'caregiver_link')->update(['status' => 'retired']);
    DB::table('consent_documents')->insert([...array_diff_key((array) $document, ['id' => 1]), 'version' => 3, 'status' => 'published']);

    PeopleFixtures::api('POST', "/api/v1/caregiver-links/{$row->id}/accept", ['code' => $code], PeopleFixtures::app($caregiver))->assertOk();

    $link = CaregiverLink::query()->sole();
    $second = ConsentRecord::query()->where('target_type', 'caregiver_link')->sole();
    expect($second->only(['person_id', 'given_by_user_id', 'consent_document_id', 'action', 'method', 'context', 'device_session_id', 'target_id']))->toBe([
        'person_id' => $child->id, 'given_by_user_id' => $user->id, 'consent_document_id' => $first->consent_document_id, 'action' => 'given',
        'method' => $first->method, 'context' => 'caregiver_link', 'device_session_id' => $first->device_session_id, 'target_id' => $link->id,
    ])->and(ConsentRecord::query()->where('context', 'caregiver_link')->count())->toBe(2);
});

it('opens no recordings grant once the setting is off', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$caregiver] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = sriCaregiver($user, $person, $caregiver, ['bookings']);
    // Sent while the setting was on, accepted when it is off again (the default).
    DB::table('account_invitations')->where('id', $row->id)->update(['scopes' => '{bookings,recordings}']);
    expect(app(SettingsService::class)->bool('caregiver.may_share_recordings'))->toBeFalse()->and($row->refresh()->scopes)->toBe(['bookings', 'recordings']);

    PeopleFixtures::api('POST', "/api/v1/caregiver-links/{$row->id}/accept", ['code' => $code], PeopleFixtures::app($caregiver))
        ->assertOk()->assertJsonPath('scopes', ['bookings']);

    expect(AccessGrant::query()->where('source', 'caregiver_link')->orderBy('scope')->pluck('scope')->all())->toBe(['bookings', 'profile']);
});

it('ends the invitations of a frozen account', function (string $kind, string $side): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $invited] = PeopleFixtures::patient('Nasrin');
    if ($kind === 'caregiver') {
        [$row, $code] = sriCaregiver($user, $person, $invitee);
    } else {
        $group = PeopleFixtures::group($person);
        $sent = PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/invitations", ['phone' => $invitee->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'], PeopleFixtures::app($user, stepUp: true))
            ->assertCreated()->json();
        [$row, $code] = [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
    }
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);
    $form = ['code' => $code] + ($kind === 'caregiver' ? [] : ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]]);

    if ($side === 'web') {
        PeopleFixtures::web($invitee);
        $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $form);
        expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')]);
    } else {
        $url = $kind === 'caregiver' ? "/api/v1/caregiver-links/{$row->id}/accept" : "/api/v1/family-invitations/{$row->id}/accept";
        PeopleFixtures::api('POST', $url, $form, PeopleFixtures::app($invitee))->assertConflict()->assertJsonPath('code', 'invitation_ended');
    }

    expect(CaregiverLink::query()->count())->toBe(0)
        ->and(FamilyMember::query()->where('person_id', $invited->id)->count())->toBe(0)
        ->and($row->refresh()->accepted_user_id)->toBeNull();
})->with(['caregiver', 'family_adult'])->with(['web', 'app']);
