<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 14: one invitation table for the three kinds. Step 1 builds the model and its factory; the
 * invitation Actions and routes (create, accept with the code, decline, cancel, expiry) add their cases here.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

it('makes a valid pending invitation of each kind with its factory', function (string $state, string $kind): void {
    $invitation = AccountInvitation::factory()->{$state}()->create()->refresh();

    expect($invitation->kind)->toBe($kind)
        ->and($invitation->status)->toBe('pending')
        ->and(strlen((string) $invitation->phone_hash))->toBe(32)
        ->and($invitation->phone_last3)->toMatch('/\A\d{3}\z/')
        ->and($invitation->expires_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($invitation->code_attempts)->toBe(0);
})->with([
    'family adult' => ['familyAdult', 'family_adult'],
    'caregiver' => ['caregiver', 'caregiver'],
    'own account' => ['ownAccount', 'own_account'],
]);

it('casts the phone hash and the code hash as raw bytes and the scopes as a list', function (): void {
    $phoneHash = BlindIndex::of(BlindIndex::PHONE, '+8801711000123');
    $invitation = AccountInvitation::factory()->caregiver(['bookings', 'payments'])->create(['phone_hash' => $phoneHash, 'phone_last3' => '123']);
    $code = InviteCodeMac::newCode();
    $invitation->forceFill(['invite_code_hash' => InviteCodeMac::of($invitation->id, $code)])->save();
    $fresh = $invitation->refresh();

    expect($fresh->phone_hash)->toBe($phoneHash)
        ->and(InviteCodeMac::matches($fresh->id, $code, $fresh->invite_code_hash))->toBeTrue()
        ->and($fresh->scopes)->toBe(['bookings', 'payments']);
});

/*
 * The family kind end to end (web and API). The caregiver kind's own rules are CaregiverLinkTest's; the code is
 * InvitationCodeTest's; the two-connection races are AccountsRaceTest's.
 */

/** The invite form as the page posts it. */
function invForm(string $phone, array $change = []): array
{
    return array_replace(['phone' => $phone, 'confirmed' => true, 'relationship' => 'spouse'], $change);
}

/** The E.164 number of an account. */
function invPhone(User $user): string
{
    return (string) $user->refresh()->phone_enc;
}

/** @return list<string> the texts sent to a number */
function invTexts(string $phone): array
{
    return MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (MessageLog $row): string => (string) $row->body_enc)->all();
}

/** Signs $holder in with a step-up, invites $phone into $group and returns the invitation with the code shown. @return array{0: AccountInvitation, 1: string} */
function invSend(User $holder, FamilyGroup $group, string $phone, array $change = []): array
{
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm($phone, $change), '/app/family/invite')
        ->assertStatus(303)->assertRedirect('/app/family/invite')->assertSessionHasNoErrors();
    [, $props] = PeopleFixtures::page('/app/family/invite');

    return [AccountInvitation::query()->where('family_group_id', $group->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail(), (string) $props['issuedCode']];
}

/** @return array{ticks: array<string, bool>, versions: array<string, int>, code: string} */
function invAccept(string $code, array $change = []): array
{
    return array_replace(['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]], $change);
}

function invNotices(User $user, string $key): Collection
{
    return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->get();
}

it('invites an adult only when the grown-up dependants whose records they will see have agreed', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::dependant($group, 'Tuni');
    $father = PeopleFixtures::dependant($group, 'Abdul Karim', '1950-02-01', 'father');
    $row = (string) DB::table('family_members')->where('person_id', $father->id)->value('id');
    PeopleFixtures::web($user, stepUp: true);

    [$component, $props] = PeopleFixtures::page('/app/family/invite');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])->and($props['grownDependants'])->toBe([['id' => $row, 'name' => 'Abdul Karim']]);

    $send = fn (array $change) => PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm('01711000321', $change), '/app/family/invite');
    expect(PeopleFixtures::errors($send([])))->toBe(['agreed' => __('accounts_errors.dependants_agreed_required')])
        ->and(PeopleFixtures::errors($send(['agreed' => false, 'dependants' => [$row]])))->toBe(['agreed' => __('accounts_errors.dependants_agreed_required')])
        ->and(PeopleFixtures::errors($send(['agreed' => true, 'dependants' => []])))->toBe(['agreed' => __('accounts_errors.family_changed')])
        ->and(AccountInvitation::query()->count())->toBe(0);

    $send(['agreed' => true, 'dependants' => [$row]])->assertSessionHasNoErrors();
    $line = json_decode((string) DB::table('audit_logs')->where('subject_id', AccountInvitation::query()->sole()->id)->where('action', 'invitation.created')->value('after'), true);
    expect($line['agreed_for'])->toBe([$father->id]);
});

it('opens the invite form with exactly the props of the contract, with and without a group', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page('/app/family/invite');
    expect($component)->toBe('patient/account/invite-adult')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['group'])->toBeNull()->and($props['pending'])->toBe([])->and($props['issuedCode'])->toBeNull()
        ->and($props['actions'])->toBe(['submit' => '/app/family/invitations', 'back' => '/app/family']);

    $group = PeopleFixtures::group($person);
    [, $props] = PeopleFixtures::page('/app/family/invite');
    expect($props['group'])->toBe(['groupId' => $group->id, 'name' => $group->name])
        ->and($props['actions']['submit'])->toBe("/app/family/{$group->id}/invitations");
});

it('sends an invitation: stored by hash, one SMS that names nobody, waiting on the page with the number masked', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person);

    [$row] = invSend($holder, $group, '01711-000 321');

    expect($row->only(['kind', 'phone_last3', 'family_group_id', 'person_id', 'relationship', 'invited_by', 'status', 'code_attempts']))->toBe([
        'kind' => 'family_adult', 'phone_last3' => '321', 'family_group_id' => $group->id, 'person_id' => null, 'relationship' => 'spouse',
        'invited_by' => $holder->id, 'status' => 'pending', 'code_attempts' => 0,
    ])
        ->and($row->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801711000321'))
        ->and($row->expires_at->equalTo(CarbonImmutable::now()->addDays(7)))->toBeTrue()
        ->and($row->sms_sent_at)->not->toBeNull();
    $texts = invTexts('+8801711000321');
    expect($texts)->toHaveCount(1)->and($texts[0])->not->toContain('Karim')->not->toMatch('/\d{6}/');
    [, $props] = PeopleFixtures::page('/app/family/invite');
    expect($props['pending'])->toHaveCount(1)
        ->and($props['pending'][0])->toMatchArray(['invitationId' => $row->id, 'phoneMasked' => '*******321', 'relationship' => 'spouse'])
        ->and((string) json_encode($props))->not->toContain('1711000321');
    $audit = AccessFixtures::audits('invitation.created');
    expect($audit)->toHaveCount(1)->and((string) $audit[0]->after)->not->toContain('1711000321');
});

it('follows accounts.invite_valid_days', function (): void {
    app(SettingsService::class)->asSystem()->set('accounts.invite_valid_days', 2, SettingScope::global(), 'Test');
    [$holder, $person] = PeopleFixtures::patient();

    [$row] = invSend($holder, PeopleFixtures::group($person), '01711000321');

    expect($row->expires_at->equalTo(CarbonImmutable::now()->addDays(2)))->toBeTrue();
});

it('makes the first group together with the first invitation, once', function (): void {
    [$user] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('post', '/app/family/invitations', invForm('01711000321'), '/app/family/invite')->assertRedirect('/app/family/invite')->assertSessionHasNoErrors();
    expect(FamilyGroup::query()->sole()->holder_user_id)->toBe($user->id)->and(AccountInvitation::query()->count())->toBe(1);

    $again = PeopleFixtures::form('post', '/app/family/invitations', invForm('01711000322'), '/app/family/invite');
    expect(PeopleFixtures::errors($again))->toBe(['form' => __('accounts_errors.already_holds_family')])->and(AccountInvitation::query()->count())->toBe(1);
});

it('leaves no group behind when the first invitation is refused', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user, stepUp: true);

    $answer = PeopleFixtures::form('post', '/app/family/invitations', invForm(invPhone($user)));

    expect(PeopleFixtures::errors($answer))->toBe(['phone' => __('accounts_errors.invite_self')])->and(FamilyGroup::query()->count())->toBe(0);
});

it('refuses before anything is written', function (string $case, string $field, string $code): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person, max: $case === 'full' ? 2 : 6);
    [$member, $adult] = PeopleFixtures::patient('Salma');
    PeopleFixtures::adult($group, $adult);
    if ($case === 'already waiting') {
        invSend($holder, $group, '01711000321');
    }
    $before = AccountInvitation::query()->count();
    PeopleFixtures::web($holder, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm(match ($case) {
        'own number' => invPhone($holder), 'already member' => invPhone($member), default => '01711000321',
    }));

    expect(PeopleFixtures::errors($answer))->toBe([$field => __("accounts_errors.{$code}")])->and(AccountInvitation::query()->count())->toBe($before);
})->with([
    ['own number', 'phone', 'invite_self'],
    ['already member', 'phone', 'already_member'],
    ['already waiting', 'phone', 'already_invited'],
    ['full', 'form', 'family_full'],
]);

it('refuses a wrong form on its field', function (array $change, string $field): void {
    [$holder, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    PeopleFixtures::web($holder, stepUp: true);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm('01711000321', $change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(AccountInvitation::query()->count())->toBe(0);
})->with([
    'not a mobile number' => [['phone' => '02-9876543'], 'phone'],
    'no number' => [['phone' => ''], 'phone'],
    'not confirmed' => [['confirmed' => false], 'confirmed'],
    'confirmed missing' => [['confirmed' => null], 'confirmed'],
    'a relationship off the list' => [['relationship' => 'boss'], 'relationship'],
]);

it('needs a fresh step-up and no cool-off to invite', function (): void {
    [$holder, $person] = PeopleFixtures::patient();
    $url = '/app/family/'.PeopleFixtures::group($person)->id.'/invitations';
    PeopleFixtures::web($holder);
    PeopleFixtures::form('post', $url, invForm('01711000321'))->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $holder->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', $url, invForm('01711000321'))->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect(AccountInvitation::query()->count())->toBe(0);
});

it('lets only the holder invite and cancel', function (string $who): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person);
    [$row] = invSend($holder, $group, '01711000321');
    [$user, $other] = PeopleFixtures::patient('Salma');
    if ($who === 'adult') {
        PeopleFixtures::adult($group, $other);
    }
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm('01711000322'))->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::form('delete', "/app/family/{$group->id}/invitations/{$row->id}")->assertStatus(303)->assertSessionHasErrors('form');
    expect(AccountInvitation::query()->count())->toBe(1)->and($row->refresh()->status)->toBe('pending');
})->with(['adult', 'stranger']);

it('tells the inviter the same whether the number has an account or not', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$known] = PeopleFixtures::patient('Known');
    $group = PeopleFixtures::group($person);
    $props = [];
    foreach ([invPhone($known), '+8801711000321'] as $phone) {
        PeopleFixtures::web($holder, stepUp: true);
        PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm($phone))->assertSessionHasNoErrors();
        [, $page] = PeopleFixtures::page('/app/family/invite');
        $props[] = [strlen((string) $page['issuedCode']), array_keys($page['pending'][0]), array_keys($page)];
    }

    expect($props[0])->toBe($props[1]);
});

it('texts one number once a day whoever invites it, and never uses the budget of its sign-in codes', function (): void {
    foreach (['Karim', 'Salma'] as $i => $name) {
        [$holder, $person] = PeopleFixtures::patient($name);
        [$row] = invSend($holder, PeopleFixtures::group($person), '01711000321');
        expect($row->sms_sent_at === null)->toBe($i === 1);
    }

    expect(invTexts('+8801711000321'))->toHaveCount(1)
        ->and(AccountInvitation::query()->where('status', 'pending')->count())->toBe(2)
        ->and(RateLimits::hitPhone('otp_send', 'per_phone', BlindIndex::of(BlindIndex::PHONE, '+8801711000321')))->toBeNull()
        ->and(RateLimiter::attempts('otp_send:per_phone:'.bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801711000321'))))->toBe(1);
});

it('limits the invitations of one account (rate_limits.invites)', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.invites', [2, 60], SettingScope::global(), 'Test');
    [$holder, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);

    invSend($holder, $group, '01711000321');
    invSend($holder, $group, '01711000322');
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", invForm('01711000323'));

    expect(AccountInvitation::query()->count())->toBe(2);
});

it('shows the invitee only the kind until it is accepted', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Salma');
    [$row] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));
    PeopleFixtures::web($invitee);

    [$component, $props] = PeopleFixtures::page('/app/invitations');

    expect($component)->toBe('patient/account/invitations')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['actions'])->toBe(['back' => '/app/family'])
        ->and($props['invitations'])->toHaveCount(1)
        ->and($props['invitations'][0])->toMatchArray([
            'invitationId' => $row->id, 'kind' => 'family_adult', 'codeLength' => 6, 'turnsOnTwoStep' => false,
            'acceptUrl' => "/app/invitations/{$row->id}/accept", 'declineUrl' => "/app/invitations/{$row->id}/decline",
        ])
        ->and(array_column($props['invitations'][0]['documents'], 'key'))->toBe(['family_membership'])
        ->and((string) json_encode($props))->not->toContain('Karim')->not->toContain($holder->id);
});

it('joins the family on accept: the member row, the consent, the role of both, the notice with the name', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($person);
    [$row, $code] = invSend($holder, $group, invPhone($invitee));
    PeopleFixtures::web($invitee);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code), '/app/invitations')
        ->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    $member = FamilyMember::query()->where('person_id', $salma->id)->sole();
    expect($member->only(['family_group_id', 'member_role', 'relationship', 'can_manage_dependants', 'left_at']))
        ->toBe(['family_group_id' => $group->id, 'member_role' => 'adult', 'relationship' => 'spouse', 'can_manage_dependants' => true, 'left_at' => null])
        ->and($row->refresh()->only(['status', 'accepted_user_id']))->toBe(['status' => 'accepted', 'accepted_user_id' => $invitee->id])
        ->and($row->responded_at)->not->toBeNull();
    $consent = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.context', 'family')->sole(['r.person_id', 'r.given_by_user_id', 'r.action', 'd.key']);
    expect([$consent->person_id, $consent->given_by_user_id, $consent->action, $consent->key])->toBe([$salma->id, $invitee->id, 'given', 'family_membership']);
    foreach ([$holder, $invitee] as $user) {
        expect(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)
            ->whereNull('user_roles.revoked_at')->where('roles.code', 'FAD')->count())->toBe(1);
    }
    $notice = invNotices($holder, 'accounts.invitation_accepted')->sole();
    expect($notice->person_id)->toBe($salma->id)->and(PeopleFixtures::notice('accounts.invitation_accepted')->body_enc)->toContain('Salma');
    expect(AccessFixtures::audits('invitation.accepted'))->toHaveCount(1)->and(AccessFixtures::audits('family_member.added'))->toHaveCount(1);
});

it('accepts into a group that is exactly full with the invitation counted', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    [$row, $code] = invSend($holder, PeopleFixtures::group($person, max: 2), invPhone($invitee));
    PeopleFixtures::web($invitee);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code))->assertSessionHasNoErrors();

    expect(FamilyMember::query()->where('person_id', $salma->id)->whereNull('left_at')->count())->toBe(1);
});

it('does not join without the tick, or on another version of the text', function (array $change, string $field): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    [$row, $code] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));
    PeopleFixtures::web($invitee);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code, $change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])
        ->and($row->refresh()->only(['status', 'code_attempts']))->toBe(['status' => 'pending', 'code_attempts' => 0])
        ->and(FamilyMember::query()->where('person_id', $salma->id)->count())->toBe(0);
})->with([[['ticks' => ['family_membership' => false]], 'ticks'], [['versions' => ['family_membership' => 4]], 'versions']]);

it('answers 404 to every other account, also with the right code', function (string $verb): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Salma');
    [$stranger] = PeopleFixtures::patient('Stranger');
    [$row, $code] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));

    foreach ([$stranger, $holder] as $user) {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::form('post', "/app/invitations/{$row->id}/{$verb}", invAccept($code))->assertNotFound();
    }
    expect($row->refresh()->only(['status', 'code_attempts']))->toBe(['status' => 'pending', 'code_attempts' => 0]);
})->with(['accept', 'decline']);

it('tells the inviter of a decline by the last three digits, never by name', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Salma');
    [$row] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));
    PeopleFixtures::web($invitee);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/decline", [], '/app/invitations')->assertStatus(303)->assertSessionHasNoErrors();

    $notice = invNotices($holder, 'accounts.invitation_declined')->sole();
    expect($row->refresh()->status)->toBe('declined')
        ->and(PeopleFixtures::notice('accounts.invitation_declined')->body_enc)->toContain($row->phone_last3)->not->toContain('Salma')
        ->and($notice->person_id)->toBeNull();
});

it('ends an invitation for good once it is declined, cancelled, expired, or its inviter is gone', function (string $how): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($person);
    [$row, $code] = invSend($holder, $group, invPhone($invitee));
    match ($how) {
        'cancelled' => PeopleFixtures::form('delete', "/app/family/{$group->id}/invitations/{$row->id}", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors(),
        'expired' => $this->clock->advance('7 days'),
        'dissolved' => FamilyMember::query()->where('family_group_id', $group->id)->update(['left_at' => CarbonImmutable::now()]),
        default => null,
    };
    PeopleFixtures::web($invitee);
    if ($how === 'declined') {
        PeopleFixtures::form('post', "/app/invitations/{$row->id}/decline");
    }

    [, $props] = PeopleFixtures::page('/app/invitations');
    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code));

    expect($how === 'dissolved' ? [] : $props['invitations'])->toBe([])
        ->and(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_ended')])
        ->and(FamilyMember::query()->where('person_id', $salma->id)->count())->toBe(0);
})->with(['declined', 'cancelled', 'expired', 'dissolved']);

it('takes a new invitation for the same number once the old one has expired, without waiting for the job', function (): void {
    [$holder, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    [$old] = invSend($holder, $group, '01711000321');
    $this->clock->advance('8 days');

    [$new] = invSend($holder, $group, '01711000321');

    expect($new->id)->not->toBe($old->id)->and($old->refresh()->status)->toBe('expired')->and($new->status)->toBe('pending');
});

it('answers already_member to an invitee who joined another way, and spends nothing', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($person);
    [$row, $code] = invSend($holder, $group, invPhone($invitee));
    PeopleFixtures::adult($group, $salma);
    PeopleFixtures::web($invitee);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code));

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.already_member')])->and($row->refresh()->status)->toBe('pending');
});

it('invites, accepts and declines from the app', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($person);
    $url = "/api/v1/families/{$group->id}/invitations";

    PeopleFixtures::api('POST', $url, invForm(invPhone($invitee)), PeopleFixtures::app($holder))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    $sent = PeopleFixtures::api('POST', $url, invForm(invPhone($invitee)), PeopleFixtures::app($holder, stepUp: true))->assertCreated();
    expect($sent->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_keys($sent->json()))->toBe(['id', 'phone_masked', 'expires_at', 'code']);

    PeopleFixtures::api('POST', "/api/v1/family-invitations/{$sent->json('id')}/accept", invAccept($sent->json('code')), PeopleFixtures::app($invitee))->assertOk()->assertJsonPath('status', 'accepted');
    expect(FamilyMember::query()->where('person_id', $salma->id)->whereNull('left_at')->count())->toBe(1);
    PeopleFixtures::api('POST', "/api/v1/family-invitations/{$sent->json('id')}/decline", [], PeopleFixtures::app($invitee))->assertConflict()->assertJsonPath('code', 'invitation_ended');
});

/* The notices to the inviter, read through the model (`notifications.body_enc` is encrypted). */

it('names the accepter to the inviter, so a stranger who got in is seen and removed', function (): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    [$row, $code] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));
    PeopleFixtures::web($invitee);
    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code))->assertSessionHasNoErrors();

    $notice = PeopleFixtures::notice('accounts.invitation_accepted');

    expect([$notice->user_id, $notice->person_id])->toBe([$holder->id, $salma->id])->and($notice->body_enc)->toContain('Salma')
        ->and(AccessFixtures::audits('invitation.accepted'))->toHaveCount(1)->and(AccessFixtures::audits('family_member.added'))->toHaveCount(1);
});

it('says a decline and a stopped invitation with three digits and no name', function (string $how): void {
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Salma');
    app(SettingsService::class)->asSystem()->set('otp.max_attempts', 3, SettingScope::global(), 'Test');
    [$row, $code] = invSend($holder, PeopleFixtures::group($person), invPhone($invitee));
    PeopleFixtures::web($invitee);
    if ($how === 'accounts.invitation_declined') {
        PeopleFixtures::form('post', "/app/invitations/{$row->id}/decline")->assertSessionHasNoErrors();
    } else {
        foreach ([1, 2, 3] as $try) {
            PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code === '000000' ? '000001' : '000000'));
        }
        // The right code comes too late.
        expect(PeopleFixtures::errors(PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", invAccept($code))))->toBe(['form' => __('accounts_errors.invitation_ended')]);
    }

    $notice = PeopleFixtures::notice($how);

    expect($row->refresh()->status)->toBe($how === 'accounts.invitation_declined' ? 'declined' : 'void')
        ->and([$notice->user_id, $notice->person_id])->toBe([$holder->id, null])
        ->and($notice->body_enc)->toContain($row->phone_last3)->not->toContain('Salma');
})->with(['accounts.invitation_declined', 'accounts.invitation_void']);

it('sends one SMS for ten invitations to one number from two accounts, and leaves its sign-in budget whole (decision 14)', function (): void {
    foreach (['Karim', 'Salma'] as $name) {
        [$holder, $person] = PeopleFixtures::patient($name);
        $group = PeopleFixtures::group($person);
        foreach (range(1, 5) as $round) {
            [$row] = invSend($holder, $group, '01711000321');
            PeopleFixtures::form('delete', "/app/family/{$group->id}/invitations/{$row->id}")->assertSessionHasNoErrors();
        }
    }

    expect(AccountInvitation::query()->where('status', 'cancelled')->count())->toBe(10)
        ->and(AccountInvitation::query()->whereNotNull('sms_sent_at')->count())->toBe(1)
        ->and(invTexts('+8801711000321'))->toHaveCount(1)
        ->and(RateLimiter::attempts('otp_send:per_phone:'.bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801711000321'))))->toBe(0);
});
