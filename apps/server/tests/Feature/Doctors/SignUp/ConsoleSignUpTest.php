<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SignUpFixtures;

/*
 * The two first pages of the public doctor sign-up (plan-WP-11 decision 5): a number, a code, one answer whatever the number.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
});

/** The live sign-up tickets. @return list<object> */
function wp11SignUpTickets(): array
{
    return DB::table('auth_tickets')->where('kind', 'sign_up')->whereNull('consumed_at')->get()->all();
}

it('shows the number first, with the papers to have at hand', function (): void {
    $page = ApplyFixtures::props('/console/sign-up', 'console/sign-up/start');

    $needed = DoctorDocumentType::query()->where('is_active', true)->where('is_required', true)
        ->where('required_when', DoctorDocumentType::ALWAYS)->orderBy('sort')->pluck('name_en')->all();
    expect($page)->toMatchArray(['isOpen' => true, 'step' => 'phone', 'phoneMasked' => null, 'codeLength' => 6, 'resendAfterSeconds' => 0, 'problem' => null])
        ->and($needed)->not->toBe([])
        ->and(array_column($page['documentsNeeded'], 'en'))->toBe($needed)
        ->and($page['actions'])->toBe(['sendCode' => '/console/sign-up/code', 'verifyCode' => '/console/sign-up/verify', 'signIn' => '/console/sign-in']);
    expect(ApplyFixtures::page('/console/sign-up')->headers->get('Cache-Control'))->toContain('no-store');
});

it('goes from the number to the code to the account page, and never shows the number or the ticket', function (): void {
    $phone = FlowsFixtures::phone();

    SignUpFixtures::sendCode('0'.substr($phone, 4))->assertStatus(303)->assertRedirect('/console/sign-up');
    $page = ApplyFixtures::props('/console/sign-up', 'console/sign-up/start');
    expect($page['step'])->toBe('code')
        ->and($page['phoneMasked'])->toBe('*******'.substr($phone, -3))
        ->and($page['resendAfterSeconds'])->toBeGreaterThan(0)
        ->and(DB::table('otp_codes')->pluck('purpose')->all())->toBe(['doctor_sign_up']);

    SignUpFixtures::verify($phone, (string) FlowsFixtures::code($phone))->assertStatus(303)->assertRedirect('/console/sign-up/account');
    $answer = ApplyFixtures::page('/console/sign-up/account')->assertOk();
    $account = ApplyFixtures::props('/console/sign-up/account', 'console/sign-up/account');
    $ticket = (string) session('sign_in.ticket');
    expect($account['phoneMasked'])->toBe('*******'.substr($phone, -3))
        ->and($account['languages'])->toBe(['bn', 'en', 'hi', 'ur', 'ar'])
        ->and($account['sexes'])->toBe(['female', 'male', 'other'])
        ->and($account['actions'])->toBe(['submit' => '/console/sign-up/account', 'cancel' => '/console/sign-up/cancel'])
        ->and($ticket)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($answer->getContent())->not->toContain($ticket)->not->toContain(substr($phone, 4))
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(wp11SignUpTickets())->toHaveCount(1)
        ->and([wp11SignUpTickets()[0]->user_id, wp11SignUpTickets()[0]->account_kind, wp11SignUpTickets()[0]->surface])->toBe([null, 'doctor', 'console']);
});

it('answers the same for a new number, a doctor of any status and a patient', function (): void {
    $seen = [];
    foreach (['new' => null, 'doctor' => ['doctor', 'active'], 'locked doctor' => ['doctor', 'locked'], 'patient' => ['patient', 'active']] as $who => $account) {
        Cache::flush();
        session()->flush();
        $phone = FlowsFixtures::phone();
        if ($account !== null) {
            User::factory()->kind($account[0])->withPhone($phone)->create(['status' => $account[1]]);
        }
        $answer = SignUpFixtures::sendCode($phone);
        $page = ApplyFixtures::props('/console/sign-up', 'console/sign-up/start');
        unset($page['phoneMasked']);
        $wrong = SignUpFixtures::verify($phone, '000000');
        $seen[$who] = [$answer->getStatusCode(), $answer->headers->get('Location'), $page, $wrong->getStatusCode(), $wrong->headers->get('Location'), session('auth_problem')];
    }

    expect($seen['new'][5]['code'])->toBe('code_invalid')
        ->and($seen['doctor'])->toBe($seen['new'])
        ->and($seen['locked doctor'])->toBe($seen['new'])
        ->and($seen['patient'])->toBe($seen['new']);
});

it('says wrong or expired when a doctor account took the number after the code went out, and gives no ticket', function (): void {
    $phone = FlowsFixtures::phone();
    SignUpFixtures::sendCode($phone);
    User::factory()->kind('doctor')->withPhone($phone)->create();

    SignUpFixtures::verify($phone, (string) FlowsFixtures::code($phone))->assertStatus(303)->assertRedirect('/console/sign-up');

    expect(session('auth_problem'))->toBe(['code' => 'code_invalid', 'minutes' => null, 'triesLeft' => null])
        ->and(wp11SignUpTickets())->toBe([]);
});

it('counts a wrong code and an old one, tells no number of tries, and gives no ticket', function (): void {
    $phone = FlowsFixtures::phone();
    SignUpFixtures::sendCode($phone);
    $code = (string) FlowsFixtures::code($phone);

    SignUpFixtures::verify($phone, SignUpFixtures::wrong($code))->assertStatus(303);
    expect(session('auth_problem'))->toBe(['code' => 'code_invalid', 'minutes' => null, 'triesLeft' => null])
        ->and(DB::table('otp_codes')->value('attempts'))->toBe(1);

    $this->clock->advance('6 minutes');
    SignUpFixtures::verify($phone, $code)->assertStatus(303);
    expect(session('auth_problem')['code'])->toBe('code_invalid')->and(wp11SignUpTickets())->toBe([]);
});

it('takes the code only for the number that asked, and only after a number', function (): void {
    ApplyFixtures::send('POST', '/console/sign-up/verify', ['phone' => FlowsFixtures::phone(), 'code' => '123456'], from: '/console/sign-up')
        ->assertStatus(303)->assertRedirect('/console/sign-up');
    expect(wp11SignUpTickets())->toBe([]);

    $phone = FlowsFixtures::phone();
    SignUpFixtures::sendCode($phone);
    SignUpFixtures::verify(FlowsFixtures::phone(), (string) FlowsFixtures::code($phone));

    expect(wp11SignUpTickets())->toBe([])->and(DB::table('otp_codes')->whereNull('consumed_at')->count())->toBe(1);
});

it('refuses a number that is none, and keeps nothing of what was typed', function (string $typed): void {
    SignUpFixtures::sendCode($typed)->assertStatus(303)->assertRedirect('/console/sign-up');

    expect(DB::table('otp_codes')->count())->toBe(0)
        ->and(json_encode(session()->all()))->not->toContain($typed)
        ->and(ApplyFixtures::props('/console/sign-up', 'console/sign-up/start')['step'])->toBe('phone');
})->with(['0171234', '+4915112345678', '01712-34567x']);

it('sends the code again for the number in the session', function (): void {
    $phone = FlowsFixtures::phone();
    SignUpFixtures::sendCode($phone);

    ApplyFixtures::send('POST', '/console/sign-up/code', ['resend' => true], from: '/console/sign-up')->assertStatus(303);

    expect(DB::table('otp_codes')->count())->toBe(2)->and(DB::table('otp_codes')->whereNull('consumed_at')->count())->toBe(1);
});

it('keeps the code steps of the sign-up and of the sign-in apart', function (): void {
    $phone = FlowsFixtures::phone();
    SignUpFixtures::sendCode($phone);

    // The sign-in page of the same browser starts at its own first step, and its verify takes no code of the sign-up.
    expect(ApplyFixtures::page('/console/sign-in')->json('props.step'))->toBe('phone');
    ApplyFixtures::send('POST', '/console/sign-in/verify', ['code' => FlowsFixtures::code($phone)], from: '/console/sign-in')->assertRedirect('/console/sign-in');
    expect(session('auth_problem')['code'])->toBe('code_required');

    $doctor = FactorsFixtures::user(['DOC'], kind: 'doctor');
    ApplyFixtures::send('POST', '/console/sign-in/code', ['phone' => $doctor->phone_enc], from: '/console/sign-in');
    expect(ApplyFixtures::props('/console/sign-up', 'console/sign-up/start')['step'])->toBe('phone');
});

it('opens the account page and its form only with a proven number', function (): void {
    ApplyFixtures::page('/console/sign-up/account')->assertRedirect('/console/sign-up');
    expect(session('auth_problem')['code'])->toBe('ticket_invalid');

    SignUpFixtures::register()->assertStatus(303)->assertRedirect('/console/sign-up');
    expect(User::query()->where('account_kind', 'doctor')->count())->toBe(0);
});

it('spends the ticket on cancel and forgets the number', function (): void {
    SignUpFixtures::proven();

    ApplyFixtures::send('POST', '/console/sign-up/cancel', from: '/console/sign-up/account')->assertStatus(303)->assertRedirect('/console/sign-up');

    expect(wp11SignUpTickets())->toBe([])
        ->and(DB::table('auth_tickets')->where('kind', 'sign_up')->count())->toBe(1)
        ->and(session('sign_in.ticket'))->toBeNull()
        ->and(session('sign_in.phone'))->toBeNull();
});

it('sends a doctor who is signed in to the own start page', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::applicant());

    foreach (['/console/sign-up', '/console/sign-up/account'] as $url) {
        ApplyFixtures::page($url)->assertRedirect('/console');
    }
});

it('lets one address start only so many applications a day', function (): void {
    SignUpFixtures::setting('rate_limits.doctor_registration', [2, 1440]);
    foreach ([303, 303, 429] as $status) {
        SignUpFixtures::sendCode(FlowsFixtures::phone())->assertStatus($status);
    }
    expect(DB::table('otp_codes')->count())->toBe(2);

    $this->clock->advance('1 hour');
    $this->travel(61)->minutes();
    SignUpFixtures::sendCode(FlowsFixtures::phone())->assertStatus(429);
});
