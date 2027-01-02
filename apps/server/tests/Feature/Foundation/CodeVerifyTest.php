<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SmallAccount;

// plan-WP-07 decisions 5 and 7, R3, R5: checking a phone code.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    $this->verify = app(VerifyCode::class);
    $this->phone = '+8801712345678';
    $this->hash = BlindIndex::of(BlindIndex::PHONE, $this->phone);
});

/** Ask for a code through the real Action and read it from the message log, as a tester does. */
function codesVerifyAsk(string $phone, string $purpose, Surface $surface, ?User $user = null): string
{
    app(RequestCode::class)->handle($phone, $purpose, $surface, 'en', $user);
    $body = MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
        ->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->body_enc;
    preg_match('/\b(\d{6})\b/', $body, $match);

    return $match[1];
}

function codesVerifyWrong(string $right): string
{
    return $right === '000000' ? '111111' : '000000';
}

function codesVerifyRow(string $hash): OtpCode
{
    return OtpCode::query()->where('phone_hash', Bytea::literal($hash))->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

it('passes the right code once and returns what the flow needs (decision 5)', function (): void {
    $code = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    $check = $this->verify->handle('01712-345678', 'sign_in', Surface::PatientWeb, $code);

    expect($check->passed)->toBeTrue()
        ->and($check->purpose)->toBe(CodePurpose::SignUp)
        ->and($check->e164)->toBe($this->phone)
        ->and($check->phoneHash)->toBe($this->hash)
        ->and($check->codeId)->toBe(codesVerifyRow($this->hash)->id)
        ->and($check->triesLeft)->toBeNull()
        ->and(codesVerifyRow($this->hash)->consumed_at?->equalTo($this->clock->now()))->toBeTrue();

    $again = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $code);
    expect($again->passed)->toBeFalse()
        ->and($again->errorCode)->toBe('code_invalid')
        ->and($again->triesLeft)->toBeNull();
});

it('tells the real purpose: sign_in when a patient account holds the number', function (): void {
    User::factory()->withPhone($this->phone)->create();
    $code = codesVerifyAsk($this->phone, 'sign_up', Surface::PatientApp);

    expect($this->verify->handle($this->phone, 'sign_up', Surface::PatientApp, $code)->purpose)->toBe(CodePurpose::SignIn);
});

it('counts a wrong code on the row, committed, and shows the tries left on the patient side only (R3, R5)', function (Surface $surface, string $kind, ?int $left): void {
    User::factory()->withPhone($this->phone)->kind($kind)->create();
    $code = codesVerifyAsk($this->phone, 'sign_in', $surface);

    $check = $this->verify->handle($this->phone, 'sign_in', $surface, codesVerifyWrong($code));

    expect($check->passed)->toBeFalse()
        ->and($check->errorCode)->toBe('code_invalid')
        ->and($check->triesLeft)->toBe($left)
        ->and(codesVerifyRow($this->hash)->attempts)->toBe(1)
        ->and(codesVerifyRow($this->hash)->consumed_at)->toBeNull();

    $problem = $check->problem();
    expect($problem->status)->toBe(422)
        ->and($problem->problemCode)->toBe('code_invalid')
        ->and($problem->field)->toBe('code');
    $left === null
        ? expect($problem->extensions)->not->toHaveKey('tries_left')
        : expect($problem->extensions['tries_left'])->toBe($left);
})->with([
    'patient web' => [Surface::PatientWeb, 'patient', 4],
    'patient app' => [Surface::PatientApp, 'patient', 4],
    'console' => [Surface::Console, 'doctor', null],
    'admin' => [Surface::Admin, 'staff', null],
]);

it('voids the code at otp.max_attempts: the right code fails after that (decision 5)', function (): void {
    $code = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);
    $wrong = codesVerifyWrong($code);

    $left = [];
    for ($i = 0; $i < 5; $i++) {
        $left[] = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $wrong)->triesLeft;
    }

    expect($left)->toBe([4, 3, 2, 1, 0])
        ->and(codesVerifyRow($this->hash)->attempts)->toBe(5)
        ->and(codesVerifyRow($this->hash)->consumed_at)->not->toBeNull();

    $late = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $code);
    expect($late->passed)->toBeFalse()->and($late->triesLeft)->toBeNull()
        ->and(codesVerifyRow($this->hash)->attempts)->toBe(5);
});

it('reads otp.max_attempts at each check', function (): void {
    SmallAccount::aside(fn () => DB::table('setting_definitions')->where('key', 'otp.max_attempts')->update(['default_value' => json_encode(3)]));
    app(SettingsService::class)->forget(['otp.max_attempts']);
    $code = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    expect($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, codesVerifyWrong($code))->triesLeft)->toBe(2);
});

it('refuses an expired code with the same answer and no tries left (decision 7)', function (): void {
    $code = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);
    $this->clock->advance('5 minutes 1 second');

    $check = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $code);

    expect($check->passed)->toBeFalse()
        ->and($check->errorCode)->toBe('code_invalid')
        ->and($check->triesLeft)->toBeNull()
        ->and(codesVerifyRow($this->hash)->consumed_at)->toBeNull()
        ->and(codesVerifyRow($this->hash)->attempts)->toBe(0);
});

it('accepts the code until its last second', function (): void {
    $code = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);
    $this->clock->advance('4 minutes 59 seconds');

    expect($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $code)->passed)->toBeTrue();
});

it('answers the same when no code was ever asked for', function (): void {
    $check = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, '123456');

    expect($check->passed)->toBeFalse()
        ->and($check->errorCode)->toBe('code_invalid')
        ->and($check->triesLeft)->toBeNull()
        ->and(OtpCode::query()->count())->toBe(0);
});

it('checks only the newest code: a voided older code no longer passes', function (): void {
    $first = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);
    $this->clock->advance('10 seconds');
    $second = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    if ($first !== $second) {
        expect($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $first)->passed)->toBeFalse();
    }
    expect($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $second)->passed)->toBeTrue();
});

it('binds a code to its phone and its purpose family', function (): void {
    User::factory()->withPhone($this->phone)->kind('doctor')->create();
    User::factory()->withPhone($this->phone)->create();
    $patientCode = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    // A patient code is not a staff code, and not a code of another number.
    expect($this->verify->handle($this->phone, 'sign_in', Surface::Console, $patientCode)->passed)->toBeFalse()
        ->and($this->verify->handle('+8801812345678', 'sign_in', Surface::PatientWeb, $patientCode)->passed)->toBeFalse()
        ->and($this->verify->handle($this->phone, 'pin_reset', Surface::PatientWeb, $patientCode)->passed)->toBeFalse()
        ->and($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $patientCode)->passed)->toBeTrue();

    $staffCode = codesVerifyAsk($this->phone, 'staff_sign_in', Surface::Console);
    $check = $this->verify->handle($this->phone, 'staff_sign_in', Surface::Console, $staffCode);
    expect($check->passed)->toBeTrue()->and($check->purpose)->toBe(CodePurpose::StaffSignIn);
});

it('treats a malformed code as a wrong one', function (string $typed): void {
    codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    $check = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $typed);

    expect($check->passed)->toBeFalse()->and($check->triesLeft)->toBe(4);
})->with(['', '12345', '1234567', 'abcdef', ' 12345']);

it('refuses a purpose that is not allowed with 422 purpose_not_allowed', function (): void {
    expect(fn () => $this->verify->handle($this->phone, 'assist_session', Surface::Admin, '123456'))
        ->toThrow(CodeProblem::class, 'purpose_not_allowed');
});

it('stores the audience of the surface on each code row (B-A2)', function (Surface $surface, string $purpose, string $kind, string $audience): void {
    User::factory()->withPhone($this->phone)->kind($kind)->create();

    codesVerifyAsk($this->phone, $purpose, $surface);

    expect(DB::table('otp_codes')->where('phone_hash', Bytea::literal($this->hash))->value('audience'))->toBe($audience);
})->with([
    'patient web' => [Surface::PatientWeb, 'sign_in', 'patient', 'patient'],
    'patient app' => [Surface::PatientApp, 'sign_in', 'patient', 'patient'],
    'console' => [Surface::Console, 'staff_sign_in', 'doctor', 'doctor'],
    'doctor app' => [Surface::DoctorApp, 'staff_sign_in', 'doctor', 'doctor'],
    'admin, staff' => [Surface::Admin, 'staff_sign_in', 'staff', 'staff'],
    'admin, partner' => [Surface::Admin, 'staff_sign_in', 'partner', 'staff'],
]);

it('refuses a code on a surface of another audience, both ways (B-A2)', function (Surface $issuedOn, Surface $checkedOn, string $purpose): void {
    foreach (['patient', 'doctor', 'staff'] as $kind) {
        User::factory()->withPhone($this->phone)->kind($kind)->create();
    }
    $code = codesVerifyAsk($this->phone, $purpose, $issuedOn);

    $check = $this->verify->handle($this->phone, $purpose, $checkedOn, $code);

    expect($check->passed)->toBeFalse()
        ->and(codesVerifyRow($this->hash)->consumed_at)->toBeNull()
        ->and($this->verify->handle($this->phone, $purpose, $issuedOn, $code)->passed)->toBeTrue();
})->with([
    'patient code on the console' => [Surface::PatientWeb, Surface::Console, 'new_device'],
    'patient code on the admin panel' => [Surface::PatientApp, Surface::Admin, 'new_device'],
    'console code on the patient web' => [Surface::Console, Surface::PatientWeb, 'new_device'],
    'admin code on the patient app' => [Surface::Admin, Surface::PatientApp, 'new_device'],
    'console code on the admin panel' => [Surface::Console, Surface::Admin, 'staff_sign_in'],
    'admin code on the console' => [Surface::Admin, Surface::Console, 'staff_sign_in'],
    'doctor app code on the admin panel' => [Surface::DoctorApp, Surface::Admin, 'staff_sign_in'],
    'admin code on the doctor app' => [Surface::Admin, Surface::DoctorApp, 'staff_sign_in'],
]);

it('accepts a code on another surface of the same audience (console and doctor app are both doctor)', function (): void {
    User::factory()->withPhone($this->phone)->kind('doctor')->create();
    $code = codesVerifyAsk($this->phone, 'staff_sign_in', Surface::DoctorApp);

    expect($this->verify->handle($this->phone, 'staff_sign_in', Surface::Console, $code)->passed)->toBeTrue();
});

it('refuses a pin_reset check on a staff surface before any write, as delivery never sends one there (B-A2, R1)', function (Surface $surface): void {
    User::factory()->withPhone($this->phone)->create();
    codesVerifyAsk($this->phone, 'pin_reset', Surface::PatientWeb);

    expect(fn () => $this->verify->handle($this->phone, 'pin_reset', $surface, '123456'))
        ->toThrow(CodeProblem::class, 'purpose_not_allowed')
        ->and(codesVerifyRow($this->hash)->attempts)->toBe(0);
})->with([Surface::Console, Surface::Admin, Surface::DoctorApp]);

it('keeps the audience NOT NULL and one of patient, doctor, staff in the database (B-A2)', function (): void {
    $row = fn (?string $audience): array => ['id' => (string) Str::uuid7(), 'phone_hash' => Bytea::literal($this->hash),
        'purpose' => 'sign_in', 'code_hash' => str_repeat('a', 64), 'expires_at' => $this->clock->now()->addMinutes(5), 'audience' => $audience];

    expect(fn () => DB::transaction(fn () => DB::table('otp_codes')->insert($row('partner'))))->toThrow(QueryException::class, 'otp_codes_audience_check')
        ->and(fn () => DB::transaction(fn () => DB::table('otp_codes')->insert($row(null))))->toThrow(QueryException::class, 'not-null')
        ->and(DB::table('otp_codes')->insert($row('doctor')))->toBeTrue();
});

it('adds the audience by a reversible migration that voids the codes issued without one (B-A2)', function (): void {
    $migration = require database_path('migrations/2026_12_15_002050_add_otp_codes_audience.php');
    $hasColumn = fn (): bool => Schema::hasColumn('otp_codes', 'audience');

    SmallAccount::aside(fn () => $migration->down());
    expect($hasColumn())->toBeFalse();
    DB::table('otp_codes')->insert(['id' => $id = (string) Str::uuid7(), 'phone_hash' => Bytea::literal($this->hash),
        'purpose' => 'sign_in', 'code_hash' => str_repeat('a', 64), 'expires_at' => $this->clock->now()->addMinutes(5)]);

    SmallAccount::aside(fn () => $migration->up());
    $old = DB::table('otp_codes')->where('id', $id)->first();
    expect($hasColumn())->toBeTrue()
        ->and($old->audience)->toBe('patient')
        ->and($old->consumed_at)->not->toBeNull();
});

// plan-WP-08 decisions 14 and 37: a server-only purpose is checked through the same optional last argument; the
// guest's phone_move_new code and the signed-in phone_change_new code never pass for each other.

it('passes a phone_move_new code only through the serverPurpose argument (plan-WP-08 decision 14)', function (): void {
    app(RequestCode::class)->handle($this->phone, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $body = MessageLog::query()->where('to_hash', Bytea::literal($this->hash))->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->body_enc;
    preg_match('/\b(\d{6})\b/', $body, $match);

    try {
        $this->verify->handle($this->phone, 'phone_move_new', Surface::PatientWeb, $match[1]);
        $this->fail('expected a refusal');
    } catch (CodeProblem $problem) {
        expect($problem->problemCode)->toBe('purpose_not_allowed');
    }

    $check = $this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $match[1], CodePurpose::PhoneMoveNew);

    expect($check->passed)->toBeTrue()
        ->and($check->purpose)->toBe(CodePurpose::PhoneMoveNew)
        ->and(codesVerifyRow($this->hash)->consumed_at)->not->toBeNull();
});

it('never lets a phone_move_new code pass a sign-in check, nor a sign-in code pass a phone_move_new check (plan-WP-08 decision 37)', function (): void {
    app(RequestCode::class)->handle($this->phone, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $move = MessageLog::query()->where('to_hash', Bytea::literal($this->hash))->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->body_enc;
    preg_match('/\b(\d{6})\b/', $move, $match);

    expect($this->verify->handle($this->phone, 'sign_in', Surface::PatientWeb, $match[1])->passed)->toBeFalse();

    $signIn = codesVerifyAsk($this->phone, 'sign_in', Surface::PatientWeb);

    expect($this->verify->handle($this->phone, 'x', Surface::PatientWeb, $signIn, CodePurpose::PhoneMoveNew)->passed)->toBeFalse();
});

it('never lets a signed-in phone_change_new code pass the guest check (plan-WP-08 decision 37)', function (): void {
    $user = User::factory()->withPhone('+8801812345678')->create();
    $code = codesVerifyAsk($this->phone, 'phone_change_new', Surface::PatientWeb, $user);

    expect($this->verify->handle($this->phone, 'x', Surface::PatientWeb, $code, CodePurpose::PhoneMoveNew)->passed)->toBeFalse()
        ->and($this->verify->handle($this->phone, 'phone_change_new', Surface::PatientWeb, $code)->passed)->toBeTrue();
});
