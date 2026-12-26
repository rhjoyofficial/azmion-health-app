<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8AF, F1 and F10: a lock ends every invitation the account has sent, in the transaction of the lock, as it spends
 * the open tickets. Before, a thief's invitation only waited: once support had opened the account again it let them in.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** $user invites $to from the app. @param 'caregiver'|'family_adult' $kind @return array{0: AccountInvitation, 1: string} the row and its code */
function leiInvite(User $user, Person|FamilyGroup $for, User $to, string $kind): array
{
    [$url, $form] = $kind === 'caregiver'
        ? ["/api/v1/profiles/{$for->id}/caregiver-links", ['scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]]]
        : ["/api/v1/families/{$for->id}/invitations", ['relationship' => 'spouse']];
    $sent = PeopleFixtures::api('POST', $url, ['phone' => $to->phone_enc, 'confirmed' => true, ...$form], PeopleFixtures::app($user, stepUp: true))
        ->assertCreated()->json();

    return [AccountInvitation::query()->findOrFail($sent['id']), $sent['code']];
}

function leiAccept(User $invitee, AccountInvitation $row, string $code, string $side): TestResponse
{
    $form = ['code' => $code] + ($row->kind === 'caregiver' ? [] : ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]]);
    if ($side === 'web') {
        PeopleFixtures::web($invitee);

        return PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $form);
    }

    return PeopleFixtures::api('POST', ($row->kind === 'caregiver' ? '/api/v1/caregiver-links/' : '/api/v1/family-invitations/').$row->id.'/accept', $form, PeopleFixtures::app($invitee));
}

/** The owner's way: the phone was moved away, the link sent to the old number freezes the account. */
function leiFreezeByLink(User $user): void
{
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    app('auth')->forgetGuards();
    test()->post('/freeze/'.AccountsFlowsFixtures::freezeToken($old))->assertOk()->assertInertia(fn ($page) => $page->where('state', 'done'));
}

function leiLock(User $user, string $way): void
{
    $way === 'freeze link' ? leiFreezeByLink($user) : app(LockAccount::class)->handle(FactorsFixtures::user(['ADM']), $user->id, 'Reported stolen phone');
    expect($user->refresh()->status)->toBe('locked');
}

function leiUnlock(User $user): void
{
    app(UnlockAccount::class)->handle(FactorsFixtures::user(['ADM']), $user->id, 'Owner verified at the desk');
    expect($user->refresh()->status)->toBe('active');
}

/** The sender with a family of their own. @return array{0: User, 1: Person, 2: FamilyGroup} */
function leiSender(): array
{
    [$user, $person] = PeopleFixtures::patient('Karim Ali');

    return [$user, $person, PeopleFixtures::group($person)];
}

it('an invitation sent before a lock is over after the unlock', function (string $way, string $kind, string $side): void {
    [$user, $person, $group] = leiSender();
    [$invitee, $invited] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = leiInvite($user, $kind === 'caregiver' ? $person : $group, $invitee, $kind);

    leiLock($user, $way);
    expect($row->refresh()->status)->toBe('cancelled');
    leiUnlock($user);
    $answer = leiAccept($invitee, $row, $code, $side);

    if ($side === 'web') {
        expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')]);
    } else {
        $answer->assertConflict()->assertJsonPath('code', 'invitation_ended');
    }
    expect(CaregiverLink::query()->count())->toBe(0)
        ->and(FamilyMember::query()->where('person_id', $invited->id)->count())->toBe(0)
        ->and($row->refresh()->only(['status', 'accepted_user_id', 'code_attempts']))->toBe(['status' => 'cancelled', 'accepted_user_id' => null, 'code_attempts' => 0]);
})->with(['freeze link', 'staff lock'])->with(['caregiver', 'family_adult'])->with(['web', 'app']);

it('writes one audit row per ended invitation, with the reason, and leaves what is already over alone', function (): void {
    [$user, $person, $group] = leiSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    [$other] = PeopleFixtures::patient('Salma');
    [$first] = leiInvite($user, $person, $invitee, 'caregiver');
    [$second] = leiInvite($user, $group, $invitee, 'family_adult');
    [$declined] = leiInvite($user, $person, $other, 'caregiver');
    DB::table('account_invitations')->where('id', $declined->id)->update(['status' => 'declined', 'responded_at' => now()]);

    leiLock($user, 'staff lock');

    $rows = AccessFixtures::audits('invitation.cancelled');
    expect(array_column($rows, 'subject_id'))->toEqualCanonicalizing([$first->id, $second->id])
        ->and(array_values(array_unique(array_column($rows, 'reason'))))->toBe(['account_locked'])
        ->and($declined->refresh()->status)->toBe('declined');
});

it('shows the invitee no open invitation of a locked account (F10)', function (): void {
    [$user, $person] = leiSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    leiInvite($user, $person, $invitee, 'caregiver');
    PeopleFixtures::web($invitee);
    expect(PeopleFixtures::page('/app/invitations')[1]['invitations'])->toHaveCount(1);

    leiLock($user, 'staff lock');

    PeopleFixtures::web($invitee);
    expect(PeopleFixtures::page('/app/invitations')[1]['invitations'])->toBe([]);
});

it('keeps an invitation the locked account has received, and one of another sender', function (): void {
    [$sender, , $group] = leiSender();
    [$user, $person] = PeopleFixtures::patient('Nasrin');
    [$received, $code] = leiInvite($sender, $group, $user, 'family_adult');

    leiLock($user, 'staff lock');
    expect($received->refresh()->status)->toBe('pending');
    leiUnlock($user);
    leiAccept($user, $received, $code, 'app')->assertOk();

    expect(FamilyMember::query()->where('person_id', $person->id)->whereNull('left_at')->count())->toBe(1);
});

it('lets the owner send the invitation again after the unlock', function (string $kind): void {
    [$user, $person, $group] = leiSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    $for = $kind === 'caregiver' ? $person : $group;
    [$old] = leiInvite($user, $for, $invitee, $kind);
    leiLock($user, 'staff lock');
    leiUnlock($user);

    [$row, $code] = leiInvite($user->refresh(), $for, $invitee, $kind);
    leiAccept($invitee, $row, $code, 'app')->assertOk();

    expect([$old->refresh()->status, $row->refresh()->status])->toBe(['cancelled', 'accepted']);
})->with(['caregiver', 'family_adult']);

it('ends an invitation that was being sent at the moment of the lock, at the unlock', function (): void {
    [$user, $person] = leiSender();
    [$invitee] = PeopleFixtures::patient('Nasrin');
    [$row, $code] = leiInvite($user, $person, $invitee, 'caregiver');
    leiLock($user, 'staff lock');
    // Stands in for the send that commits just after the lock did: the lock could not see its row yet.
    DB::table('account_invitations')->where('id', $row->id)->update(['status' => 'pending']);

    leiUnlock($user);

    expect($row->refresh()->status)->toBe('cancelled');
    leiAccept($invitee, $row, $code, 'app')->assertConflict()->assertJsonPath('code', 'invitation_ended');
});
