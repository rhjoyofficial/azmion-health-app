<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeCheck;
use App\Modules\Foundation\Support\CodePurpose;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;

/*
 * A code that a health worker asks for, sent to somebody else's number (plan-WP-24 decision 20): it belongs to the login that asked. In the
 * hands of a second worker it is a wrong code, with one try less, and nothing says why.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    $this->phone = FlowsFixtures::phone();
    $this->patient = User::factory()->kind('patient')->withPhone($this->phone)->create();
    [$this->rina, $this->other] = User::factory()->kind('staff')->count(2)->create()->all();
    $this->ask = fn (?User $by, CodePurpose $purpose = CodePurpose::AssistSession) => app(RequestCode::class)
        ->handle($this->phone, $purpose->value, Surface::Admin, 'en', serverPurpose: $purpose, askedBy: $by);
    $this->check = fn (string $code, ?User $by, CodePurpose $purpose = CodePurpose::AssistSession): CodeCheck => app(VerifyCode::class)
        ->handle($this->phone, $purpose->value, Surface::Admin, $code, $purpose, askedBy: $by);
    $this->sent = fn (): string => (string) FlowsFixtures::code($this->phone);
});

it('keeps who asked, and opens for them', function (): void {
    ($this->ask)($this->rina);

    $row = OtpCode::query()->sole();
    expect([$row->purpose, $row->audience, $row->asked_by_user_id])->toBe(['assist_session', 'staff', $this->rina->id]);
    $check = ($this->check)(($this->sent)(), $this->rina);
    expect($check->passed)->toBeTrue()->and($check->codeId)->toBe($row->id)->and($check->purpose)->toBe(CodePurpose::AssistSession);
});

it('is a wrong code in the hands of anybody else: the same answer, one try less, and still good for who asked', function (): void {
    ($this->ask)($this->rina);
    $code = ($this->sent)();

    $stolen = ($this->check)($code, $this->other);
    $wrong = ($this->check)($code === '111111' ? '222222' : '111111', $this->rina);

    expect($stolen->passed)->toBeFalse()->and(get_object_vars($stolen))->toBe(get_object_vars($wrong))
        ->and(OtpCode::query()->sole()->attempts)->toBe(2)
        ->and(($this->check)($code, $this->rina)->passed)->toBeTrue();
});

it('dies when others have tried it too often', function (): void {
    ($this->ask)($this->rina);
    $code = ($this->sent)();
    for ($try = 0; $try < 5; $try++) {
        ($this->check)($code, $this->other);
    }

    expect(($this->check)($code, $this->rina)->passed)->toBeFalse();
});

it('ends when a second worker asks for one for the same number', function (): void {
    ($this->ask)($this->rina);
    $first = ($this->sent)();
    $this->clock->advance('1 minute');
    ($this->ask)($this->other);
    $second = ($this->sent)();

    expect(OtpCode::query()->whereNull('consumed_at')->sole()->asked_by_user_id)->toBe($this->other->id)
        ->and(($this->check)($first, $this->rina)->passed)->toBeFalse()
        ->and(($this->check)($second, $this->rina)->passed)->toBeFalse()
        ->and(($this->check)($second, $this->other)->passed)->toBeTrue();
});

it('uses up the code only in the hands of who asked, in the statement itself', function (): void {
    ($this->ask)($this->rina);
    $id = OtpCode::query()->sole()->id;
    $use = function (?string $by) use ($id): int {
        [$sql, $bindings] = VerifyCode::consumeStatement($id, $this->clock->now(), 5, $by);

        return count(DB::select($sql, $bindings));
    };

    expect($use($this->other->id))->toBe(0)->and($use(null))->toBe(0)->and($use($this->rina->id))->toBe(1);
});

it('is never asked for without a name, and no name is given where a code belongs to the number alone', function (): void {
    foreach ([CodePurpose::AssistSession, CodePurpose::ConsentProof] as $purpose) {
        expect(fn () => ($this->ask)(null, $purpose))->toThrow(LogicException::class)
            ->and(fn () => ($this->check)('123456', null, $purpose))->toThrow(LogicException::class);
    }
    foreach ([CodePurpose::DoctorSignUp, CodePurpose::AlarmPhone, CodePurpose::PhoneMoveNew, CodePurpose::StaffSignIn] as $purpose) {
        expect(fn () => ($this->ask)($this->rina, $purpose))->toThrow(LogicException::class)
            ->and(fn () => ($this->check)('123456', $this->rina, $purpose))->toThrow(LogicException::class);
    }

    expect(OtpCode::query()->count())->toBe(0);
});

it('leaves the own codes of the patient alone, and they are none for a worker', function (): void {
    app(RequestCode::class)->handle($this->phone, 'sign_in', Surface::PatientWeb, 'en');
    $own = ($this->sent)();
    $this->clock->advance('1 minute');
    ($this->ask)($this->rina);

    expect(OtpCode::query()->where('purpose', 'sign_in')->sole()->asked_by_user_id)->toBeNull()
        ->and(($this->check)($own, $this->rina)->passed)->toBeFalse()
        ->and(app(VerifyCode::class)->handle($this->phone, 'sign_in', Surface::PatientWeb, ($this->sent)())->passed)->toBeFalse()
        ->and(app(VerifyCode::class)->handle($this->phone, 'sign_in', Surface::PatientWeb, $own)->passed)->toBeTrue();
});

it('goes to an active patient only; for every other number a row stands there that no code opens', function (string $status): void {
    User::query()->whereKey($this->patient->id)->update(['status' => $status, 'closed_at' => $status === 'closed' ? $this->clock->now() : null]);

    ($this->ask)($this->rina);

    expect(FlowsFixtures::code($this->phone))->toBeNull()
        ->and(OtpCode::query()->sole()->asked_by_user_id)->toBe($this->rina->id)
        ->and(($this->check)('123456', $this->rina)->passed)->toBeFalse()
        ->and(OtpCode::query()->sole()->attempts)->toBe(1);
})->with(['locked', 'closed']);
