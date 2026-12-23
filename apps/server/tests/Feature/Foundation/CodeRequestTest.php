<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\Models\AuthEvent;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\OtpHasher;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// plan-WP-07 decisions 5 to 8, R3, R25: asking for a phone code.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    $this->request = app(RequestCode::class);
    $this->phone = '+8801712345678';
    $this->hash = BlindIndex::of(BlindIndex::PHONE, $this->phone);
});

/** The rows written for one phone. */
function codesRowsFor(string $hash): array
{
    return [
        'codes' => OtpCode::query()->where('phone_hash', Bytea::literal($hash))->orderBy('created_at')->orderBy('id')->get(),
        'messages' => MessageLog::query()->where('to_hash', Bytea::literal($hash))->orderBy('created_at')->orderBy('id')->get(),
    ];
}

function codesCodeIn(string $body): string
{
    expect(preg_match('/\b(\d{6})\b/', $body, $match))->toBe(1);

    return $match[1];
}

it('sends a sign-up code to a new number on the patient side, stored only as a keyed hash (decisions 5, 6, 8)', function (): void {
    $answer = $this->request->handle('01712 345678', 'sign_in', Surface::PatientWeb, 'en');

    expect($answer->e164)->toBe($this->phone)
        ->and($answer->phoneHash)->toBe($this->hash);

    ['codes' => $codes, 'messages' => $messages] = codesRowsFor($this->hash);
    expect($codes)->toHaveCount(1)->and($messages)->toHaveCount(1);

    $code = $codes->first();
    $message = $messages->first();
    $plain = codesCodeIn($message->body_enc);

    expect($code->purpose)->toBe('sign_up')
        ->and($code->attempts)->toBe(0)
        ->and($code->consumed_at)->toBeNull()
        ->and($code->expires_at->equalTo($this->clock->now()->addMinutes(5)))->toBeTrue()
        ->and($code->code_hash)->not->toContain($plain)
        ->and((new OtpHasher)->check($code->id, $plain, $code->code_hash))->toBeTrue()
        ->and($message->channel)->toBe('sms')
        ->and($message->provider)->toBe('log_only')
        ->and($message->status)->toBe('logged')
        ->and($message->template_key)->toBe('otp.sign_up')
        ->and($message->to_masked)->toBe('*******678')
        ->and($message->body_enc)->toBe("Your Dorodi code is {$plain}. It works for 5 minutes. Never share it.");
});

it('writes the Bangla text with the Bangla brand name', function (): void {
    $this->request->handle($this->phone, 'sign_up', Surface::PatientWeb, 'bn');

    $body = codesRowsFor($this->hash)['messages']->first()->body_enc;
    $plain = codesCodeIn($body);

    expect($body)->toBe("আপনার দরদী কোড {$plain}। এটি 5 মিনিট কাজ করবে। কাউকে জানাবেন না।");
});

it('treats sign_up and sign_in alike on request and stores the real purpose (decision 6)', function (string $asked): void {
    User::factory()->withPhone($this->phone)->create();

    $answer = $this->request->handle($this->phone, $asked, Surface::PatientApp);

    expect($answer->purpose)->toBe(CodePurpose::SignIn)
        ->and(codesRowsFor($this->hash)['codes']->pluck('purpose')->all())->toBe(['sign_in'])
        ->and(codesRowsFor($this->hash)['messages']->first()->template_key)->toBe('otp.sign_in');
})->with(['sign_up', 'sign_in']);

it('voids the older live code of the same phone and purpose, with a code_voided event (decision 5, R26)', function (): void {
    $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb);
    $this->clock->advance('10 seconds');
    $this->request->handle($this->phone, 'sign_up', Surface::PatientWeb);

    $codes = codesRowsFor($this->hash)['codes'];
    expect($codes)->toHaveCount(2)
        ->and($codes[0]->consumed_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($codes[1]->consumed_at)->toBeNull();

    $event = AuthEvent::query()->sole();
    expect($event->event)->toBe('code_voided')
        ->and($event->factor)->toBe('code')
        ->and($event->user_id)->toBeNull()
        ->and($event->phone_hash)->toBe($this->hash);
});

it('names the account on code_voided when one holds the phone', function (): void {
    $doctor = User::factory()->withPhone($this->phone)->kind('doctor')->create();

    $this->request->handle($this->phone, 'staff_sign_in', Surface::Console);
    $this->clock->advance('10 seconds');
    $this->request->handle($this->phone, 'sign_in', Surface::Console);

    expect(AuthEvent::query()->sole()->user_id)->toBe($doctor->id)
        ->and(codesRowsFor($this->hash)['codes']->pluck('purpose')->unique()->all())->toBe(['staff_sign_in']);
});

it('does not void a live code of another purpose', function (): void {
    User::factory()->withPhone($this->phone)->create();

    $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb);
    $this->request->handle($this->phone, 'pin_reset', Surface::PatientWeb);

    expect(codesRowsFor($this->hash)['codes']->whereNull('consumed_at'))->toHaveCount(2)
        ->and(AuthEvent::query()->count())->toBe(0);
});

it('refuses server-only and unknown purposes with 422 purpose_not_allowed and writes nothing (RT-50)', function (string $purpose, Surface $surface): void {
    try {
        $this->request->handle($this->phone, $purpose, $surface);
        $this->fail('expected a refusal');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(422)->and($problem->problemCode)->toBe('purpose_not_allowed');
    }

    expect(OtpCode::query()->count())->toBe(0)->and(MessageLog::query()->count())->toBe(0);
})->with([
    'caregiver_invite' => ['caregiver_invite', Surface::PatientWeb],
    'consent_proof' => ['consent_proof', Surface::PatientApp],
    'assist_session' => ['assist_session', Surface::Admin],
    'unknown' => ['open_sesame', Surface::Console],
    'staff code on the patient side' => ['staff_sign_in', Surface::PatientWeb],
    'phone move without a signed-in user' => ['phone_change_new', Surface::PatientWeb],
]);

it('refuses a number that is not a Bangladesh mobile with 422 phone_invalid, field phone', function (): void {
    try {
        $this->request->handle('01212345678', 'sign_in', Surface::PatientWeb);
        $this->fail('expected a refusal');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(422)
            ->and($problem->problemCode)->toBe('phone_invalid')
            ->and($problem->field)->toBe('phone')
            ->and($problem->getMessage())->not->toContain('1212345678');
    }

    expect(OtpCode::query()->count())->toBe(0);
});

it('answers 503 sms_unavailable from the binding alone, before any account or code lookup (R3)', function (): void {
    app()->bind(SmsSender::class, fn () => new class implements SmsSender
    {
        public function available(): bool
        {
            return false;
        }

        public function send(string $to, string $body, string $templateKey): void
        {
            throw new LogicException('never called');
        }
    });
    $request = app(RequestCode::class);
    User::factory()->withPhone($this->phone)->kind('staff')->create();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        $request->handle($this->phone, 'sign_in', Surface::Admin);
        $this->fail('expected a refusal');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(503)->and($problem->problemCode)->toBe('sms_unavailable');
    }

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'users') || str_contains($sql, 'otp_codes'))->all())->toBe([])
        ->and(OtpCode::query()->count())->toBe(0)
        ->and(MessageLog::query()->count())->toBe(0);
});

it('counts the per-phone limit on every request, also when no account holds the number (decision 29, R3)', function (Surface $surface): void {
    for ($i = 0; $i < 5; $i++) {
        $this->request->handle($this->phone, 'sign_in', $surface);
    }

    try {
        $this->request->handle($this->phone, 'sign_in', $surface);
        $this->fail('expected 429');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(429)
            ->and($problem->problemCode)->toBe('too_many_attempts')
            ->and($problem->extensions['retry_after_seconds'])->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(3600)
            ->and($problem->headers['Retry-After'])->toBe((string) $problem->extensions['retry_after_seconds']);
    }

    // Another number is not affected; the same number is free again after the window.
    $this->request->handle('+8801812345678', 'sign_in', $surface);
    $this->clock->advance('61 minutes');
    $this->request->handle($this->phone, 'sign_in', $surface);
    expect(true)->toBeTrue();
})->with([Surface::PatientWeb, Surface::Console, Surface::Admin]);

it('reads the per-phone limit from rate_limits.otp_send at each request', function (): void {
    codesRequestSetting('rate_limits.otp_send', ['per_device' => [10, 60], 'per_ip' => [60, 60], 'per_phone' => [2, 60]]);

    $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb);
    $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb);

    expect(fn () => $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb))
        ->toThrow(CodeProblem::class, 'too_many_attempts');
});

it('always queues the delivery job, on every surface, whether or not an account exists (R3)', function (Surface $surface, ?string $kind): void {
    Queue::fake();
    if ($kind !== null) {
        User::factory()->withPhone($this->phone)->kind($kind)->create();
    }

    $this->request->handle($this->phone, 'sign_in', $surface);

    Queue::assertPushed(DeliverCode::class, 1);
    expect(OtpCode::query()->count())->toBe(0);
})->with([
    'patient, new number' => [Surface::PatientWeb, null],
    'console, doctor' => [Surface::Console, 'doctor'],
    'console, no account' => [Surface::Console, null],
    'admin, staff' => [Surface::Admin, 'staff'],
    'admin, no account' => [Surface::Admin, null],
]);

it('queues the delivery encrypted, so the phone number never sits in the queue in plain text', function (): void {
    $job = new DeliverCode($this->phone, CodePurpose::SignIn, Surface::PatientWeb, 'bn', null);

    expect($job)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([5, 30, 60]);
});

it('writes a staff code only for an active account of the surface kind (decision 7, R3)', function (Surface $surface, string $kind, string $status, bool $written): void {
    User::factory()->withPhone($this->phone)->kind($kind)->create(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);

    $this->request->handle($this->phone, 'sign_in', $surface);

    $codes = codesRowsFor($this->hash)['codes'];
    expect($codes)->toHaveCount($written ? 1 : 0);
    if ($written) {
        expect($codes->first()->purpose)->toBe('staff_sign_in')
            ->and(codesRowsFor($this->hash)['messages']->first()->template_key)->toBe('otp.staff_sign_in');
    }
})->with([
    'console, active doctor' => [Surface::Console, 'doctor', 'active', true],
    'console, locked doctor' => [Surface::Console, 'doctor', 'locked', false],
    'console, patient only' => [Surface::Console, 'patient', 'active', false],
    'console, staff only' => [Surface::Console, 'staff', 'active', false],
    'admin, active staff' => [Surface::Admin, 'staff', 'active', true],
    'admin, active partner' => [Surface::Admin, 'partner', 'active', true],
    'admin, closed staff' => [Surface::Admin, 'staff', 'closed', false],
    'admin, doctor only' => [Surface::Admin, 'doctor', 'active', false],
    'doctor app, active doctor' => [Surface::DoctorApp, 'doctor', 'active', true],
]);

it('sends a patient-side code also to a locked or closed account, so the answer leaks nothing (decision 7)', function (string $status): void {
    User::factory()->withPhone($this->phone)->create(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);

    $this->request->handle($this->phone, 'sign_up', Surface::PatientWeb);

    expect(codesRowsFor($this->hash)['codes']->pluck('purpose')->all())->toBe(['sign_in']);
})->with(['locked', 'closed']);

it('never sends a PIN reset code on the staff side; the patient side gets one when the account exists (R1)', function (): void {
    User::factory()->withPhone($this->phone)->kind('doctor')->create();
    User::factory()->withPhone($this->phone)->create();

    $this->request->handle($this->phone, 'pin_reset', Surface::Console);
    expect(codesRowsFor($this->hash)['codes'])->toHaveCount(0);

    $this->request->handle($this->phone, 'pin_reset', Surface::PatientWeb);
    expect(codesRowsFor($this->hash)['codes']->pluck('purpose')->all())->toBe(['pin_reset']);

    // A number without an account gets a stand-in row (verifier round 2 N1, departure B-N1) and no SMS: the wrong-code
    // answer must not tell the two apart. ForgotPinEnumerationTest holds the whole sequence.
    $this->request->handle('+8801999999999', 'pin_reset', Surface::PatientWeb);
    $unknown = BlindIndex::of(BlindIndex::PHONE, '+8801999999999');
    expect(codesRowsFor($unknown)['codes']->pluck('purpose')->all())->toBe(['pin_reset'])
        ->and(OtpCode::query()->count())->toBe(2)
        ->and(MessageLog::query()->where('to_hash', Bytea::literal($unknown))->count())->toBe(0);
});

it('sends a PIN reset code also to a switched-off patient, and none to a locked one (plan-WP-08 decision 51)', function (string $status, bool $sent): void {
    User::factory()->withPhone($this->phone)->create(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);

    $this->request->handle($this->phone, 'pin_reset', Surface::PatientWeb);

    // A stand-in row is stored for the others (B-N1), so the answer tells nothing.
    expect(codesRowsFor($this->hash)['codes']->pluck('purpose')->all())->toBe(['pin_reset'])
        ->and(MessageLog::query()->where('to_hash', Bytea::literal($this->hash))->count())->toBe($sent ? 1 : 0);
})->with(['closed' => ['closed', true], 'locked' => ['locked', false]]);

it('sends the phone move codes: the new number always, the old one only to the signed-in account (decision 38)', function (): void {
    $user = User::factory()->withPhone($this->phone)->create();
    $new = '+8801898765432';
    $newHash = BlindIndex::of(BlindIndex::PHONE, $new);

    $this->request->handle($new, 'phone_change_new', Surface::PatientWeb, 'bn', $user);
    $this->request->handle($this->phone, 'phone_change_old', Surface::PatientWeb, 'bn', $user);
    $this->request->handle('+8801711111111', 'phone_change_old', Surface::PatientWeb, 'bn', $user);

    expect(codesRowsFor($newHash)['codes']->pluck('purpose')->all())->toBe(['phone_change_new'])
        ->and(codesRowsFor($this->hash)['codes']->pluck('purpose')->all())->toBe(['phone_change_old'])
        ->and(OtpCode::query()->count())->toBe(2);
});

it('sends a new-device code only when an active account of the surface kind holds the number', function (): void {
    User::factory()->withPhone($this->phone)->create();

    $this->request->handle($this->phone, 'new_device', Surface::PatientApp);
    $this->request->handle('+8801811111111', 'new_device', Surface::PatientApp);

    expect(OtpCode::query()->pluck('purpose')->all())->toBe(['new_device']);
});

/** A setting changed for the test as its catalogue default (no settings write path, so no step-up needed). */
function codesRequestSetting(string $key, mixed $value): void
{
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
}

// plan-WP-08 decisions 14 and 37 (hand-over 8.5 of plan-WP-11): server-only purposes go through one optional last
// argument; the guest's number-move code phone_move_new is one of them.

it('sends a server-only purpose through the serverPurpose argument and never reads the asked string (plan-WP-08 decision 14)', function (string $asked): void {
    $answer = $this->request->handle($this->phone, $asked, Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $rows = codesRowsFor($this->hash);

    expect($answer->purpose)->toBe(CodePurpose::PhoneMoveNew)
        ->and($rows['codes'])->toHaveCount(1)
        ->and($rows['codes'][0]->purpose)->toBe('phone_move_new')
        ->and($rows['codes'][0]->audience)->toBe('patient')
        ->and($rows['messages'])->toHaveCount(1);
})->with(['sign_in', 'open_sesame', '']);

it('writes the phone_move_new code for every number and names no account, with or without one (plan-WP-08 decision 37)', function (): void {
    $other = '+8801812345678';
    User::factory()->withPhone($other)->create();

    $this->request->handle($this->phone, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $this->request->handle($other, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $this->request->handle($other, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);

    expect(codesRowsFor($this->hash)['codes'])->toHaveCount(1)
        ->and(codesRowsFor(BlindIndex::of(BlindIndex::PHONE, $other))['codes'])->toHaveCount(2)
        ->and(AuthEvent::query()->where('event', 'code_voided')->pluck('user_id')->all())->toBe([null]);
});

it('refuses phone_move_new asked by name on every surface with 422 purpose_not_allowed and writes nothing (plan-WP-08 decision 37)', function (Surface $surface): void {
    try {
        $this->request->handle($this->phone, 'phone_move_new', $surface);
        $this->fail('expected a refusal');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(422)->and($problem->problemCode)->toBe('purpose_not_allowed');
    }

    expect(OtpCode::query()->count())->toBe(0)->and(MessageLog::query()->count())->toBe(0);
})->with([Surface::PatientWeb, Surface::PatientApp, Surface::Console, Surface::Admin]);

it('voids only older phone_move_new codes of the phone, never a live sign-in code (plan-WP-08 decision 37)', function (): void {
    $this->request->handle($this->phone, 'sign_in', Surface::PatientWeb, 'en');
    $this->request->handle($this->phone, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);
    $this->request->handle($this->phone, 'x', Surface::PatientWeb, 'en', null, CodePurpose::PhoneMoveNew);

    $live = OtpCode::query()->where('phone_hash', Bytea::literal($this->hash))->whereNull('consumed_at')->orderBy('purpose')->pluck('purpose')->all();

    expect($live)->toBe(['phone_move_new', 'sign_up']);
});

it('keeps phone_move_new off the requestable list, in a purpose family of its own', function (): void {
    expect(CodePurpose::forRequest('phone_move_new', Surface::PatientWeb))->toBeNull()
        ->and(CodePurpose::PhoneMoveNew->storedValues())->toBe(['phone_move_new']);
});
