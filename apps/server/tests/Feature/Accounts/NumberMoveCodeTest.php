<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 37, the guest's own code and ticket of the lost-number page (PA-98): POST /app/lost-number/code and
 * /verify, and their API twins. The server alone sets the purpose phone_move_new; a right code gives a phone_move ticket
 * that needs no account. The guest's code and ticket never open the signed-in number change, nor the other way round.
 * The Foundation halves are in CodeRequestTest, CodeVerifyTest and AuthTicketTest.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** The live tickets of a kind. @return list<object> */
function numberMoveTickets(string $kind = 'phone_move'): array
{
    return DB::table('auth_tickets')->where('kind', $kind)->orderBy('id')->get()->all();
}

it('shows the web guest the number, the code and the form in turn, and never the ticket or the full number', function (): void {
    $phone = FlowsFixtures::phone();

    [$component, $number] = PeopleFixtures::page('/app/lost-number');
    expect($component)->toBe('patient/auth/lost-number')
        ->and(AccountsPagesContract::mismatches($component, $number))->toBe([])
        ->and($number['step'])->toBe('number')
        ->and($number['newPhoneMasked'])->toBeNull()
        ->and($number['codeLength'])->toBe(6)
        ->and($number['maxUploadMb'])->toBeInt()
        ->and($number['evidenceKinds'])->toBe(['nid_photo', 'birth_certificate'])
        ->and($number['actions'])->toMatchArray(['sendCode' => '/app/lost-number/code', 'verifyCode' => '/app/lost-number/verify', 'submit' => '/app/lost-number']);

    $this->post('/app/lost-number/code', ['phone' => $phone])->assertStatus(303)->assertRedirect('/app/lost-number');
    [, $code] = PeopleFixtures::page('/app/lost-number');
    expect($code['step'])->toBe('code')
        ->and($code['newPhoneMasked'])->toBe('*******'.substr($phone, -3))
        ->and($code['resendAfterSeconds'])->toBeGreaterThan(0)
        ->and(json_encode($code))->not->toContain(substr($phone, 4));

    $this->post('/app/lost-number/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->assertStatus(303)->assertRedirect('/app/lost-number');
    $page = PeopleFixtures::visit('/app/lost-number')->assertOk();
    [$component, $form] = PeopleFixtures::page('/app/lost-number');
    expect($form['step'])->toBe('form')
        ->and(AccountsPagesContract::mismatches($component, $form))->toBe([])
        ->and(numberMoveTickets())->toHaveCount(1)
        ->and($page->getContent())->not->toContain('phone_move')
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(session('sign_in.ticket'))->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($page->getContent())->not->toContain((string) session('sign_in.ticket'));
});

it('sends the code again for the number in the session, and goes back to the number step without its ticket', function (): void {
    $phone = FlowsFixtures::phone();
    $this->post('/app/lost-number/code', ['phone' => $phone]);
    $first = FlowsFixtures::code($phone);

    $this->post('/app/lost-number/code', ['resend' => true])->assertStatus(303);
    $second = FlowsFixtures::code($phone);
    expect(DB::table('otp_codes')->where('purpose', 'phone_move_new')->count())->toBe(2)
        ->and(DB::table('otp_codes')->where('purpose', 'phone_move_new')->whereNull('consumed_at')->count())->toBe(1)
        ->and($first)->not->toBeNull();

    $this->post('/app/lost-number/verify', ['phone' => $phone, 'code' => $second])->assertStatus(303);
    [, $form] = PeopleFixtures::page('/app/lost-number');
    $this->post($form['actions']['changeNumber'])->assertStatus(303)->assertRedirect('/app/lost-number');
    [, $page] = PeopleFixtures::page('/app/lost-number');
    expect($page['step'])->toBe('number')
        ->and($page['newPhoneMasked'])->toBeNull()
        ->and(session('sign_in.ticket'))->toBeNull();
});

it('gives the app a phone_move ticket on a right code: of no account, tied to the proven number, for auth.ticket_minutes', function (): void {
    $phone = FlowsFixtures::phone();

    MoveFixtures::sendCode('api', $phone)->assertStatus(202)->assertJsonPath('sent', true)->assertHeader('Cache-Control', 'no-store, private');
    $answer = MoveFixtures::verifyCode('api', $phone, (string) FlowsFixtures::code($phone))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $tickets = numberMoveTickets();
    $minutes = app(SettingsService::class)->int('auth.ticket_minutes');
    expect($answer->json('ticket'))->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and(array_keys($answer->json()))->toEqualCanonicalizing(['ticket', 'ticket_expires_at'])
        ->and($tickets)->toHaveCount(1)
        ->and($tickets[0]->user_id)->toBeNull()
        ->and($tickets[0]->consumed_at)->toBeNull()
        ->and(DB::table('auth_tickets')->where('kind', 'phone_move')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count())->toBe(1)
        ->and((int) $this->clock->now()->diffInMinutes($tickets[0]->expires_at))->toBe($minutes)
        ->and(json_encode($tickets[0]->state_enc))->not->toContain(substr($phone, 4));
});

it('reads no purpose from the request: whatever a caller names, the guest routes send and check phone_move_new', function (string $side): void {
    $phone = FlowsFixtures::phone();

    MoveFixtures::sendCode($side, $phone, ['purpose' => 'sign_in']);
    expect(DB::table('otp_codes')->pluck('purpose')->all())->toBe(['phone_move_new']);

    test()->postJson(MoveFixtures::base($side).'/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone), 'purpose' => 'sign_in']);
    expect(numberMoveTickets())->toHaveCount(1);
})->with(['web', 'api']);

it('refuses phone_move_new asked by name on every code route, and writes no code', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;

    foreach (['patient', 'doctor'] as $app) {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => $app, 'purpose' => 'phone_move_new'])
            ->assertStatus(422)->assertJsonPath('code', 'purpose_not_allowed');
    }
    foreach (['app', 'console', 'admin'] as $surface) {
        $this->postJson("/{$surface}/sign-in/code", ['phone' => $phone, 'purpose' => 'phone_move_new']);
    }
    $this->postJson('/app/pin/forgot/code', ['phone' => $phone, 'purpose' => 'phone_move_new']);

    expect(DB::table('otp_codes')->where('purpose', 'phone_move_new')->count())->toBe(0);
});

it('never lets the guest code finish the signed-in number change, nor the number-change code the guest check', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    $change = AccountsFlowsFixtures::codeFor($new);

    // The right code of the signed-in change, on the guest route.
    MoveFixtures::verifyCode('api', $new, $change)->assertStatus(422)->assertJsonPath('code', 'code_invalid');
    expect(numberMoveTickets())->toBe([]);

    // The right guest code of the same number, in the signed-in change.
    $guest = MoveFixtures::guestCode($new);
    if ($guest === $change) {
        $guest = MoveFixtures::guestCode($new);
    }
    $this->postJson("/api/v1/me/phone-change/{$started['requestId']}/confirm", [
        'ticket' => $started['ticket'], 'old_code' => AccountsFlowsFixtures::codeFor($old), 'new_code' => $guest,
    ], PeopleFixtures::app($user, true))->assertStatus(422)->assertJsonPath('code', 'code_invalid');

    expect($user->refresh()->phone_enc)->toBe($old);
});

it('voids only older guest codes of the number: a live sign-in or number-change code stays good', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone])->assertStatus(202);
    $signIn = (string) FlowsFixtures::code($phone);

    MoveFixtures::sendCode('api', $phone)->assertStatus(202);

    expect(app(VerifyCode::class)->handle($phone, 'sign_in', Surface::PatientApp, $signIn)->passed)->toBeTrue();
});

it('refuses a phone_move ticket wherever a ticket of an account or a sign-up is asked', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, FlowsFixtures::phone(), 'bn');
    // The guest proves the very number of the account: the strongest ticket this flow can give.
    $ticket = MoveFixtures::ticket($phone);

    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '927361', 'pin_confirmation' => '927361'])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
    $this->postJson("/api/v1/me/phone-change/{$started['requestId']}/confirm", ['ticket' => $ticket, 'old_code' => '123456', 'new_code' => '123456'],
        PeopleFixtures::app($user, true))->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(DB::table('auth_tickets')->where('kind', 'phone_move')->whereNull('consumed_at')->count())->toBe(1);
});

it('gives one send answer for every number: a patient, a locked patient, a staff member, nobody', function (string $side): void {
    $locked = FlowsFixtures::patient();
    $locked->forceFill(['status' => 'locked'])->save();
    $seen = [];
    foreach (['patient' => (string) FlowsFixtures::patient()->phone_enc, 'locked' => (string) $locked->phone_enc,
        'staff' => (string) FlowsFixtures::login(['OPS'])->phone_enc, 'nobody' => FlowsFixtures::phone()] as $case => $phone) {
        $seen[$case] = MoveFixtures::seen(MoveFixtures::sendCode($side, $phone));
        expect(FlowsFixtures::code($phone))->not->toBeNull($case);
        $this->flushSession();
    }

    expect(array_unique(array_map(serialize(...), $seen)))->toHaveCount(1, (string) json_encode($seen))
        ->and($seen['patient'][0])->toBe($side === 'web' ? 303 : 202);
})->with(['web', 'api']);

it('answers 429 with Retry-After on the send, per phone and per IP', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [10, 60], 'per_ip' => [60, 60], 'per_phone' => [2, 60]]);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $phone);
    MoveFixtures::sendCode($side, $phone);
    $perPhone = MoveFixtures::sendCode($side, $phone)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect((int) $perPhone->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(DB::table('otp_codes')->count())->toBe(2);

    // Another number, over the count of the address.
    MoveFixtures::setting('rate_limits.otp_send', ['per_device' => [10, 60], 'per_ip' => [3, 60], 'per_phone' => [50, 60]]);
    $perIp = MoveFixtures::sendCode($side, FlowsFixtures::phone())->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect((int) $perIp->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(DB::table('otp_codes')->count())->toBe(2);
})->with(['web', 'api']);

it('answers 429 with Retry-After on the check, per phone and per IP', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_verify', ['per_phone' => [2, 30], 'per_ip' => [60, 60]]);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $phone);
    $code = (string) FlowsFixtures::code($phone);
    MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong($code))->assertStatus(422);
    MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong($code))->assertStatus(422);
    $perPhone = MoveFixtures::verifyCode($side, $phone, $code)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect((int) $perPhone->headers->get('Retry-After'))->toBeGreaterThan(0);

    MoveFixtures::setting('rate_limits.otp_verify', ['per_phone' => [50, 30], 'per_ip' => [2, 60]]);
    $this->flushSession();
    $other = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $other);
    $perIp = MoveFixtures::verifyCode($side, $other, (string) FlowsFixtures::code($other))->assertStatus(429);
    expect((int) $perIp->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(numberMoveTickets())->toBe([]);
})->with(['web', 'api']);

it('kills the code after otp.max_attempts wrong tries: the right one no longer passes', function (string $side): void {
    MoveFixtures::setting('rate_limits.otp_verify', ['per_phone' => [50, 30], 'per_ip' => [60, 60]]);
    MoveFixtures::setting('otp.max_attempts', 3);
    $phone = FlowsFixtures::phone();
    MoveFixtures::sendCode($side, $phone);
    $code = (string) FlowsFixtures::code($phone);

    foreach ([2, 1, 0] as $left) {
        MoveFixtures::verifyCode($side, $phone, MoveFixtures::wrong($code))->assertStatus(422)->assertJsonPath('code', 'code_invalid')->assertJsonPath('tries_left', $left);
    }
    MoveFixtures::verifyCode($side, $phone, $code)->assertStatus(422)->assertJsonPath('code', 'code_invalid');

    expect(DB::table('otp_codes')->where('purpose', CodePurpose::PhoneMoveNew->value)->value('attempts'))->toBe(3)
        ->and(numberMoveTickets())->toBe([]);
})->with(['web', 'api']);

it('refuses a number that is no Bangladesh mobile, and a check without a code sent first', function (): void {
    MoveFixtures::sendCode('api', '+14155550100')->assertStatus(422)->assertJsonPath('code', 'phone_invalid');
    MoveFixtures::sendCode('web', '12345')->assertStatus(422)->assertJsonPath('code', 'phone_invalid');
    MoveFixtures::verifyCode('api', FlowsFixtures::phone(), '123456')->assertStatus(422)->assertJsonPath('code', 'code_invalid');

    // The web keeps no number yet: back to the first step, nothing written.
    $this->post('/app/lost-number/verify', ['code' => '123456'])->assertStatus(303)->assertRedirect('/app/lost-number');
    [, $page] = PeopleFixtures::page('/app/lost-number');
    expect($page['step'])->toBe('number')
        ->and($page['problem']['code'])->toBe('code_required')
        ->and(DB::table('otp_codes')->count())->toBe(0);
});

it('keeps a code of the sign-in page and of this page apart in one browser session', function (): void {
    $phone = FlowsFixtures::phone();
    // A sign-in in progress cannot be finished here, and a lost-number step cannot be finished on the sign-in page.
    $this->post('/app/sign-in/code', ['phone' => $phone]);
    $this->post('/app/lost-number/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->assertRedirect('/app/lost-number');
    expect(numberMoveTickets())->toBe([]);

    $this->post('/app/lost-number/code', ['phone' => $phone]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/sign-in');
    $this->assertGuest();
    expect(DB::table('auth_tickets')->count())->toBe(0);
});

it('is a page for guests: a signed-in patient is sent to the app and no code goes out', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    PeopleFixtures::visit('/app/lost-number')->assertRedirect('/app');
    foreach (['code', 'verify', 'change-number'] as $step) {
        $this->post("/app/lost-number/{$step}", ['phone' => FlowsFixtures::phone(), 'code' => '123456'])->assertRedirect('/app');
    }

    expect(DB::table('otp_codes')->count())->toBe(0);
});
