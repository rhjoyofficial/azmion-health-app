<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;

/*
 * The code of the doctor sign-up, Foundation's half (plan-WP-11 decision 5, CR-11-23): doctor_sign_up is a purpose only the
 * server names. A number that already has a doctor account gets no code, and the caller is told nothing about it.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    $this->phone = FlowsFixtures::phone();
    $this->ask = fn (?string $phone = null, string $locale = 'en') => app(RequestCode::class)
        ->handle($phone ?? $this->phone, CodePurpose::DoctorSignUp->value, Surface::Console, $locale, serverPurpose: CodePurpose::DoctorSignUp);
    $this->check = fn (string $code) => app(VerifyCode::class)
        ->handle($this->phone, CodePurpose::DoctorSignUp->value, Surface::Console, $code, CodePurpose::DoctorSignUp);
});

it('sends a code of its own purpose to a number without a doctor account', function (): void {
    $answer = ($this->ask)();

    $row = OtpCode::query()->sole();
    expect($answer->purpose)->toBe(CodePurpose::DoctorSignUp)
        ->and([$row->purpose, $row->audience, $row->attempts])->toBe(['doctor_sign_up', 'doctor', 0])
        ->and(FlowsFixtures::code($this->phone))->toMatch('/^\d{6}$/')
        ->and(($this->check)((string) FlowsFixtures::code($this->phone))->passed)->toBeTrue();
});

it('sends the code to a patient and to staff too: only a doctor account counts', function (string $kind): void {
    User::factory()->kind($kind)->withPhone($this->phone)->create();

    ($this->ask)();

    expect(OtpCode::query()->pluck('purpose')->all())->toBe(['doctor_sign_up']);
})->with(['patient', 'staff']);

it('writes nothing and sends nothing for a number of a doctor account, whatever its status, and answers the same', function (string $status): void {
    User::factory()->kind('doctor')->withPhone($this->phone)->create(['status' => $status]);

    $known = ($this->ask)();
    $other = FlowsFixtures::phone();
    $new = ($this->ask)($other);

    expect(array_keys(get_object_vars($known)))->toBe(array_keys(get_object_vars($new)))
        ->and($known->purpose)->toBe($new->purpose)
        ->and(OtpCode::query()->count())->toBe(1)
        ->and(MessageLog::query()->count())->toBe(1)
        ->and(FlowsFixtures::code($this->phone))->toBeNull()
        ->and(FlowsFixtures::code($other))->not->toBeNull();
})->with(['active', 'locked', 'closed']);

it('refuses doctor_sign_up asked by name on every surface and writes nothing', function (Surface $surface): void {
    expect(fn () => app(RequestCode::class)->handle($this->phone, 'doctor_sign_up', $surface))
        ->toThrow(CodeProblem::class, 'purpose_not_allowed')
        ->and(fn () => app(VerifyCode::class)->handle($this->phone, 'doctor_sign_up', $surface, '123456'))
        ->toThrow(CodeProblem::class, 'purpose_not_allowed')
        ->and(CodePurpose::forRequest('doctor_sign_up', $surface))->toBeNull()
        ->and([OtpCode::query()->count(), MessageLog::query()->count()])->toBe([0, 0]);
})->with([Surface::PatientWeb, Surface::PatientApp, Surface::Console, Surface::Admin, Surface::DoctorApp]);

it('refuses it on the code routes of the apps', function (string $app): void {
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $this->phone, 'app' => $app, 'purpose' => 'doctor_sign_up'])
        ->assertStatus(422)->assertJsonPath('code', 'purpose_not_allowed');

    expect(OtpCode::query()->count())->toBe(0);
})->with(['patient', 'doctor']);

it('is a family of its own: neither code opens the door of the other', function (): void {
    ($this->ask)();
    $signUp = (string) FlowsFixtures::code($this->phone);
    expect(app(VerifyCode::class)->handle($this->phone, 'sign_in', Surface::Console, $signUp)->passed)->toBeFalse();

    // The doctor account exists now, so a sign-in code can be sent; it is no code of the sign-up.
    User::factory()->kind('doctor')->withPhone($this->phone)->create();
    $this->clock->advance('1 minute');
    app(RequestCode::class)->handle($this->phone, 'sign_in', Surface::Console, 'en');
    $signIn = (string) FlowsFixtures::code($this->phone);

    expect(DB::table('otp_codes')->whereNull('consumed_at')->orderBy('purpose')->pluck('purpose')->all())->toBe(['doctor_sign_up', 'staff_sign_in'])
        ->and(CodePurpose::DoctorSignUp->storedValues())->toBe(['doctor_sign_up']);
    if ($signIn !== $signUp) {
        expect(($this->check)($signIn)->passed)->toBeFalse();
    }
});

it('names no account in the row of a replaced code', function (): void {
    ($this->ask)();
    ($this->ask)();

    expect(OtpCode::query()->whereNull('consumed_at')->count())->toBe(1)
        ->and(DB::table('auth_events')->where('event', 'code_voided')->pluck('user_id')->all())->toBe([null])
        ->and(BlindIndex::of(BlindIndex::PHONE, $this->phone))->toHaveLength(32);
});
