<?php

declare(strict_types=1);

use App\Core\Crypto\InviteCodeMac;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 14: the 6-digit code the inviter passes on by voice proves the person where the SIM only proves
 * the number. It is shown to the inviter once, kept as a keyed hash, and `otp.max_attempts` wrong ones end the
 * invitation; each wrong one is counted in a transaction of its own.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** An invitation of $invitee into the group of a new holder. @return array{0: User, 1: User, 2: Person, 3: AccountInvitation, 4: string} */
function ivcSent(): array
{
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::web($holder, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => $invitee->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'], '/app/family/invite')
        ->assertSessionHasNoErrors();
    [, $props] = PeopleFixtures::page('/app/family/invite');

    return [$holder, $invitee, $salma, AccountInvitation::query()->sole(), (string) $props['issuedCode']];
}

/** A code that is not $code. */
function ivcWrong(string $code): string
{
    return $code === '000000' ? '000001' : '000000';
}

function ivcForm(string $code): array
{
    return ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]];
}

it('shows the code once, on a page with encrypted history, and keeps only its keyed hash', function (): void {
    Log::spy();
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::web($holder, stepUp: true);

    $sent = PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse'], '/app/family/invite');
    $page = json_decode((string) json_encode(PeopleFixtures::visit('/app/family/invite')->assertOk()->viewData('page')), true);
    $code = $page['props']['issuedCode'];
    $row = AccountInvitation::query()->sole();

    expect($code)->toMatch('/\A\d{6}\z/')
        ->and($page['encryptHistory'])->toBeTrue()
        ->and($sent->headers->get('Location'))->not->toContain($code)
        ->and($page['url'])->not->toContain($code)
        ->and(InviteCodeMac::matches($row->id, $code, $row->invite_code_hash))->toBeTrue()
        ->and((string) json_encode(array_diff_key($page['props'], ['issuedCode' => true])))->not->toContain($code)
        ->and((string) json_encode(DB::table('audit_logs')->get()))->not->toContain($code)
        ->and((string) json_encode(DB::table('notifications')->get()))->not->toContain($code)
        ->and(AccessFixtures::audits('invitation.created'))->toHaveCount(1);
    Log::shouldNotHaveReceived('info', fn (mixed ...$with): bool => str_contains((string) json_encode($with), $code));

    // The second load and every other page have it no more.
    [, $again] = PeopleFixtures::page('/app/family/invite');
    expect($again['issuedCode'])->toBeNull();
    $home = (string) json_encode(PeopleFixtures::visit('/app/family')->assertOk()->viewData('page'));
    expect($home)->not->toContain('"'.$code.'"');
});

it('counts a wrong code and keeps the count, then takes the right one', function (): void {
    [, $invitee, $salma, $row, $code] = ivcSent();
    PeopleFixtures::web($invitee);

    $wrong = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm(ivcWrong($code)), '/app/invitations');
    expect(array_keys(PeopleFixtures::errors($wrong)))->toBe(['code'])
        ->and($row->refresh()->only(['status', 'code_attempts']))->toBe(['status' => 'pending', 'code_attempts' => 1])
        ->and(FamilyMember::query()->where('person_id', $salma->id)->count())->toBe(0);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm($code))->assertSessionHasNoErrors();
    expect($row->refresh()->status)->toBe('accepted');
});

it('ends the invitation after otp.max_attempts wrong codes, tells the inviter, and then refuses the right one', function (): void {
    app(SettingsService::class)->asSystem()->set('otp.max_attempts', 3, SettingScope::global(), 'Test');
    [$holder, $invitee, $salma, $row, $code] = ivcSent();
    PeopleFixtures::web($invitee);

    foreach ([1, 2, 3] as $try) {
        $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm(ivcWrong($code)));
    }

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.invitation_void')])
        ->and($row->refresh()->only(['status', 'code_attempts']))->toBe(['status' => 'void', 'code_attempts' => 3])
        ->and(AccessFixtures::audits('invitation.void'))->toHaveCount(1);
    $notice = DB::table('notifications')->where('user_id', $holder->id)->where('template_key', 'accounts.invitation_void')->sole();
    expect((string) $notice->body)->toContain($row->phone_last3)->not->toContain('Salma');

    $late = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm($code));
    expect(PeopleFixtures::errors($late))->toBe(['form' => __('accounts_errors.invitation_ended')])
        ->and(FamilyMember::query()->where('person_id', $salma->id)->count())->toBe(0);
});

it('takes the code typed in Bangla digits', function (): void {
    [, $invitee, , $row, $code] = ivcSent();
    PeopleFixtures::web($invitee);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm(strtr($code, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'])))
        ->assertSessionHasNoErrors();

    expect($row->refresh()->status)->toBe('accepted');
});

it('refuses a code that is not six digits as a form fault, not as a try', function (mixed $typed): void {
    [, $invitee, , $row] = ivcSent();
    PeopleFixtures::web($invitee);

    $answer = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ['code' => $typed] + ivcForm('000000'));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['code'])->and($row->refresh()->code_attempts)->toBe(0);
})->with([['12345'], ['1234567'], ['abcdef'], [''], [null], [['123456']]]);

it('never counts a try of an account the invitation is not for', function (): void {
    [, , , $row, $code] = ivcSent();
    [$stranger] = PeopleFixtures::patient('Stranger');
    PeopleFixtures::web($stranger);

    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", ivcForm(ivcWrong($code)))->assertNotFound();

    expect($row->refresh()->code_attempts)->toBe(0);
});
