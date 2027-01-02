<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\SentInvitations;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\ResetPin;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8AF2, finding 1: a person who takes the account back by a new PIN ends what was sent from it before, as a lock
 * does. The person can send again; whoever had the phone cannot. A PIN changed in the settings, by someone who knows the
 * old one, takes nothing back and ends nothing.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The sender with a family of their own. @return array{0: User, 1: Person, 2: FamilyGroup} */
function priSender(): array
{
    [$user, $person] = PeopleFixtures::patient('Karim Ali');

    return [$user, $person, PeopleFixtures::group($person)];
}

/** $user asks $to in from the app. @param 'caregiver'|'family_adult' $kind */
function priSend(User $user, Person|FamilyGroup $for, User $to, string $kind): TestResponse
{
    [$url, $form] = $kind === 'caregiver'
        ? ["/api/v1/profiles/{$for->id}/caregiver-links", ['scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]]]
        : ["/api/v1/families/{$for->id}/invitations", ['relationship' => 'spouse']];

    return PeopleFixtures::api('POST', $url, ['phone' => $to->phone_enc, 'confirmed' => true, ...$form], PeopleFixtures::app($user->refresh(), stepUp: true));
}

/** @return array{0: AccountInvitation, 1: string} the row and its code */
function priInvite(User $user, Person|FamilyGroup $for, User $to, string $kind): array
{
    $sent = priSend($user, $for, $to, $kind)->assertCreated()->json();

    return [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
}

function priAccept(User $invitee, AccountInvitation $row, string $code, string $side = 'app'): TestResponse
{
    $form = ['code' => $code] + ($row->kind === 'caregiver' ? [] : ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]]);
    if ($side === 'web') {
        PeopleFixtures::web($invitee);

        return PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $form);
    }

    return PeopleFixtures::api('POST', ($row->kind === 'caregiver' ? '/api/v1/caregiver-links/' : '/api/v1/family-invitations/').$row->id.'/accept', $form, PeopleFixtures::app($invitee));
}

function priReset(User $user): void
{
    app(ResetPin::class)->handle($user->refresh(), FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);
}

it('an invitation sent before a PIN reset lets nobody in after it', function (string $kind, string $side): void {
    [$user, $person, $group] = priSender();
    [$invitee, $invited] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = priInvite($user, $kind === 'caregiver' ? $person : $group, $invitee, $kind);

    priReset($user);
    $answer = priAccept($invitee, $row, $code, $side);

    $side === 'web'
        ? expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')])
        : $answer->assertConflict()->assertJsonPath('code', 'invitation_ended');
    expect($row->refresh()->only(['status', 'accepted_user_id', 'code_attempts']))->toBe(['status' => 'cancelled', 'accepted_user_id' => null, 'code_attempts' => 0])
        ->and(CaregiverLink::query()->count())->toBe(0)
        ->and(FamilyMember::query()->where('person_id', $invited->id)->count())->toBe(0)
        ->and(array_map(fn (object $audit): array => [$audit->subject_id, $audit->reason], AccessFixtures::audits('invitation.cancelled')))->toBe([[$row->id, 'pin_reset']]);
})->with(['caregiver', 'family_adult'])->with(['web', 'app']);

it('the person sends it again once the cool-off is over, and nobody can before that', function (string $kind): void {
    [$user, $person, $group] = priSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    $for = $kind === 'caregiver' ? $person : $group;
    [$old] = priInvite($user, $for, $invitee, $kind);
    priReset($user);

    priSend($user, $for, $invitee, $kind)->assertConflict()->assertJsonPath('code', 'cooloff_active');
    $this->clock->advance('25 hours');
    [$row, $code] = priInvite($user, $for, $invitee, $kind);
    priAccept($invitee, $row, $code)->assertOk();

    expect([$old->refresh()->status, $row->refresh()->status])->toBe(['cancelled', 'accepted']);
})->with(['caregiver', 'family_adult']);

it('a PIN changed in the settings ends no invitation', function (string $kind): void {
    [$user, $person, $group] = priSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = priInvite($user, $kind === 'caregiver' ? $person : $group, $invitee, $kind);

    app(ChangePin::class)->handle($user, FactorsFixtures::PIN, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);

    expect($row->refresh()->status)->toBe('pending');
    priAccept($invitee, $row, $code)->assertOk();
})->with(['caregiver', 'family_adult']);

it('keeps what the account has received and what somebody else has sent', function (): void {
    [$sender, , $group] = priSender();
    [$user] = PeopleFixtures::patient('Nasrin');
    [$other] = PeopleFixtures::patient('Salma');
    [$received, $code] = priInvite($sender, $group, $user, 'family_adult');
    [$elsewhere] = priInvite($sender, $group, $other, 'family_adult');

    priReset($user);

    expect([$received->refresh()->status, $elsewhere->refresh()->status])->toBe(['pending', 'pending']);
    priAccept($user->refresh(), $received, $code)->assertOk();
});

it('the audit row names the reason of the one who ended them', function (string $constant, string $reason): void {
    [$user, $person, $group] = priSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    $rows = [priInvite($user, $person, $invitee, 'caregiver')[0], priInvite($user, $group, $invitee, 'family_adult')[0]];

    DB::transaction(fn () => app(SentInvitations::class)->endAll($user->id, constant(SentInvitations::class.'::'.$constant)));

    $audits = AccessFixtures::audits('invitation.cancelled');
    expect(array_map(fn (AccountInvitation $row): string => $row->refresh()->status, $rows))->toBe(['cancelled', 'cancelled'])
        ->and(array_column($audits, 'subject_id'))->toEqualCanonicalizing(array_column($rows, 'id'))
        ->and(array_column($audits, 'reason'))->toBe([$reason, $reason]);
})->with([
    ['ACCOUNT_LOCKED', 'account_locked'], ['SIGNED_OUT_EVERYWHERE', 'signed_out_everywhere'], ['PHONE_MOVED', 'phone_moved'], ['PIN_RESET', 'pin_reset'],
]);
