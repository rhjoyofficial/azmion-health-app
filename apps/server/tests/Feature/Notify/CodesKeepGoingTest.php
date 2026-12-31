<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Notify\Sms\SmsGateway;
use App\Core\Queues\QueueName;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\TrustDevice;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Cache\RateLimiter as Counter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * The codes (plan-WP-15 decisions 2 and 6): they are never lost and never slower because of the messages. Each one is paid from
 * the pot of its kind, an answer "no" is tried again with a new code, silence is not, and no answer tells whose number it is.
 */

const CODES_NEW = '+8801911000001';

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    RateLimits::register();
    $this->sms = FakeSmsGateway::bind();
    MessageFixtures::setting('rate_limits.otp_send', ['per_device' => [1000, 60], 'per_ip' => [1000, 60], 'per_phone' => [100, 60]]);
    MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [100, 1440]]);
});

function codesAsk(string $phone, string $purpose = 'sign_in', Surface $surface = Surface::PatientWeb, ?User $user = null, ?CodePurpose $server = null, ?DeviceInfo $device = null, ?User $by = null): ?string
{
    try {
        app(RequestCode::class)->handle($phone, $purpose, $surface, 'en', $user, $server, $device, askedBy: $by);
    } catch (CodeProblem $problem) {
        return $problem->problemCode;
    }

    return null;
}

/** The job as a worker runs it, at its nth try. */
function codesRun(DeliverCode $job, int $try = 1): DeliverCode
{
    $job->withFakeQueueInteractions();
    $job->job->attempts = $try;
    app()->call([$job, 'handle']);

    return $job;
}

function codesJob(string $phone, CodePurpose $purpose = CodePurpose::SignIn, Surface $surface = Surface::PatientWeb): DeliverCode
{
    return new DeliverCode($phone, $purpose, $surface, 'en', null, (string) Str::uuid7());
}

/** @return list<string> the pot and the state of every message to this number, oldest first */
function codesRows(string $phone): array
{
    return MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->orderBy('id')->get()
        ->map(fn (MessageLog $row): string => trim("{$row->pot} {$row->status} {$row->reason}"))->all();
}

function codesLive(string $phone): ?OtpCode
{
    return OtpCode::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->whereNull('consumed_at')->where('expires_at', '>', now())->first();
}

/** @return array{User, DeviceInfo, string} a login, the device it signed in with and its token */
function codesKnownDevice(string $phone, string $kind, Surface $surface): array
{
    $user = User::factory()->withPhone($phone)->withPin('246813')->kind($kind)->create()->refresh();
    $session = DeviceSession::factory()->create(['user_id' => $user->id, 'app' => $surface->app(), 'platform' => $surface->isWeb() ? 'web' : 'android']);
    $token = app(TrustDevice::class)->handle($session);

    return [$user, new DeviceInfo($surface->app(), 'web', 'Chrome on Windows', '203.0.113.9', null, [$kind => $token]), $token];
}

/** One more device that the same login signed in with. */
function codesMoreDevice(User $user, Surface $surface): DeviceInfo
{
    $session = DeviceSession::factory()->create(['user_id' => $user->id, 'app' => $surface->app(), 'platform' => $surface->isWeb() ? 'web' : 'android']);

    return new DeviceInfo($surface->app(), 'web', 'Chrome on Windows', '203.0.113.9', null, [$user->account_kind => app(TrustDevice::class)->handle($session)]);
}

it('pays each code from the pot of its kind', function (string $purpose, Surface $surface, ?string $kind, Pot $pot, bool $server): void {
    $phone = '+8801811000001';
    $user = $kind === null ? null : User::factory()->withPhone($phone)->kind($kind)->create();
    $asked = $server ? CodePurpose::from($purpose) : null;

    expect(codesAsk($phone, $purpose, $surface, $user, $asked))->toBeNull()
        ->and(codesRows($phone))->toBe(["{$pot->value} sent"])
        ->and(app(Pots::class)->today()[$pot->value]['parts'])->toBe(1);
})->with([
    'a doctor signs in' => ['sign_in', Surface::Console, 'doctor', Pot::CodeStaff, false],
    'staff sign in' => ['staff_sign_in', Surface::Admin, 'staff', Pot::CodeStaff, false],
    'a partner signs in' => ['sign_in', Surface::Admin, 'partner', Pot::CodeStaff, false],
    'a new device of a doctor' => ['new_device', Surface::Console, 'doctor', Pot::CodeStaff, false],
    'a doctor changes the number' => ['phone_change_old', Surface::Console, 'doctor', Pot::CodeStaff, false],
    'the new number of a doctor' => ['phone_change_new', Surface::Console, 'doctor', Pot::CodeStaff, false],
    'a patient signs in' => ['sign_in', Surface::PatientWeb, 'patient', Pot::CodeKnown, false],
    'a patient forgot the PIN' => ['pin_reset', Surface::PatientWeb, 'patient', Pot::CodeKnown, false],
    'a new device of a patient' => ['new_device', Surface::PatientWeb, 'patient', Pot::CodeKnown, false],
    'a patient changes the number' => ['phone_change_old', Surface::PatientWeb, 'patient', Pot::CodeKnown, false],
    'a new number signs up' => ['sign_in', Surface::PatientWeb, null, Pot::CodeNew, false],
    'a doctor with no login signs in as a patient' => ['sign_in', Surface::PatientWeb, 'doctor', Pot::CodeNew, false],
    'a doctor signs up' => ['doctor_sign_up', Surface::Console, null, Pot::CodeNew, true],
    'a number moves' => ['phone_move_new', Surface::PatientWeb, 'patient', Pot::CodeNew, true],
]);

it('pays a code that a server sends for somebody else by what stands behind the number', function (CodePurpose $purpose, string $status, Pot $pot): void {
    User::factory()->withPhone('+8801811000001')->create(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
    User::factory()->withPhone('+8801811000002')->kind('doctor')->create();
    $pots = fn (string $phone): Pot => (fn (): Pot => $this->pot($this->purpose, BlindIndex::of(BlindIndex::PHONE, $phone)))->call(codesJob($phone, $purpose, Surface::Console));

    expect($pots('+8801811000001'))->toBe($pot)
        ->and($pots(CODES_NEW))->toBe(Pot::CodeNew)
        // A doctor without a patient login is new here.
        ->and($pots('+8801811000002'))->toBe(Pot::CodeNew);
})->with([CodePurpose::CaregiverInvite, CodePurpose::ConsentProof, CodePurpose::AssistSession])
    ->with(['open' => ['active', Pot::CodeKnown], 'switched off' => ['closed', Pot::CodeNew]]);

it('makes no code yet for the two that nothing sends, and says nothing about it', function (CodePurpose $purpose): void {
    User::factory()->withPhone('+8801811000001')->create();
    $by = $purpose->namesAsker() === true ? User::factory()->kind('staff')->create() : null;

    expect(codesAsk('+8801811000001', server: $purpose, by: $by))->toBe(codesAsk(CODES_NEW, server: $purpose, by: $by))
        ->and(codesRows('+8801811000001'))->toBe([])->and(codesRows(CODES_NEW))->toBe([]);
})->with([CodePurpose::CaregiverInvite, CodePurpose::ConsentProof]);

it('stands before every ordinary message, in the queue of what is urgent', function (): void {
    expect(codesJob(CODES_NEW)->queue)->toBe(QueueName::Critical->value);
});

it('is tried again with a new code after a clear no, three times in all, and paid once', function (): void {
    $this->sms->says(SmsAnswer::refused('no_credit'), SmsAnswer::refused('no_credit'), SmsAnswer::refused('no_credit'));
    $job = codesJob(CODES_NEW);

    codesRun($job)->assertReleased(5);
    codesRun($job, 2)->assertReleased(30);
    codesRun($job, 3)->assertNotReleased();

    expect(codesRows(CODES_NEW))->toBe(array_fill(0, 3, 'code_new failed no_credit'))
        ->and(array_unique(array_column($this->sms->handed, 'body')))->toHaveCount(3)
        ->and(app(Pots::class)->today()['code_new']['parts'])->toBe(1);
});

it('is tried again when the service says later, and arrives', function (): void {
    $this->sms->says(SmsAnswer::later(5), SmsAnswer::accepted('T-1'));
    $job = codesJob(CODES_NEW);
    codesRun($job)->assertReleased(5);
    codesRun($job, 2)->assertNotReleased();

    expect(codesRows(CODES_NEW))->toBe(['code_new failed too_fast', 'code_new sent']);
});

it('is kept when nobody knows whether it went out: a second code would end the one on its way', function (): void {
    $this->sms->says(SmsAnswer::unknown());
    $job = codesJob(CODES_NEW);
    codesRun($job)->assertNotReleased();
    $live = codesLive(CODES_NEW);

    codesRun($job, 2);
    $this->clock->advance('PT3M');
    MessageFixtures::minute();

    expect($this->sms->handed)->toHaveCount(1)->and(codesRows(CODES_NEW))->toBe(['code_new unknown'])->and(codesLive(CODES_NEW)?->id)->toBe($live?->id);
});

it('is not made twice when the queue hands the job to a second worker, before the answer or after it', function (): void {
    $job = codesJob(CODES_NEW);
    // The first worker holds the row and has no answer yet: it may be dead.
    $this->sms->says(function () use ($job): SmsAnswer {
        codesRun(clone $job, 2);

        return SmsAnswer::accepted('T-1');
    });
    codesRun($job);
    codesRun($job, 2);

    expect($this->sms->handed)->toHaveCount(1)->and(OtpCode::query()->count())->toBe(1)->and(codesRows(CODES_NEW))->toBe(['code_new sent']);
});

it('is still sent from a job that the version before this one put into the queue', function (): void {
    $old = (new ReflectionClass(DeliverCode::class))->newInstanceWithoutConstructor();
    foreach (['phone' => CODES_NEW, 'purpose' => CodePurpose::SignIn, 'surface' => Surface::PatientWeb, 'locale' => 'en', 'userId' => null] as $name => $value) {
        (new ReflectionProperty(DeliverCode::class, $name))->setValue($old, $value);
    }
    codesRun($old);

    expect(codesRows(CODES_NEW))->toBe(['code_new sent']);
});

it('is written down only on a developer PC with sample data', function (): void {
    MessageFixtures::setting('system.sample_mode', true);
    SmsBinding::register(app());
    codesAsk(CODES_NEW);
    expect((string) MessageLog::query()->sole()->body_enc)->toContain('code is');

    MessageFixtures::setting('system.sample_mode', false);
    FakeSmsGateway::bind();
    codesAsk('+8801911000002');
    expect(MessageLog::query()->orderByDesc('id')->first())->body_enc->toBeNull()->about_type->toBe('code')->template_key->toBe('otp.sign_up');
});

it('answers 503 without a service, before anything is read', function (): void {
    app()->forgetInstance(SmsGateway::class);
    MessageFixtures::setting('system.sample_mode', false);

    expect(codesAsk(CODES_NEW))->toBe('sms_unavailable')->and(MessageLog::query()->count())->toBe(0);
});

describe('an empty pot', function (): void {
    it('of the new numbers stops no doctor, no staff and no patient we know', function (): void {
        MessageFixtures::parts(['code_new' => 0]);
        User::factory()->withPhone('+8801811000001')->create();
        User::factory()->withPhone('+8801811000002')->kind('doctor')->create();
        codesAsk(CODES_NEW);
        codesAsk('+8801811000001');
        codesAsk('+8801811000002', surface: Surface::Console);

        expect(codesRows(CODES_NEW))->toBe(['code_new skipped day_limit'])
            ->and(codesRows('+8801811000001'))->toBe(['code_known sent'])
            ->and(codesRows('+8801811000002'))->toBe(['code_staff sent']);
    });

    it('of the staff only alarms', function (): void {
        MessageFixtures::parts(['code_staff' => 1]);
        User::factory()->withPhone('+8801811000002')->kind('doctor')->create();
        codesAsk('+8801811000002', surface: Surface::Console);
        codesAsk('+8801811000002', surface: Surface::Console);

        expect(codesRows('+8801811000002'))->toBe(['code_staff sent', 'code_staff sent']);
    });

    it('does not end the code that the person has', function (): void {
        codesAsk(CODES_NEW);
        $first = codesLive(CODES_NEW);
        $this->clock->advance('PT2M');
        MessageFixtures::parts(['code_new' => 1]);
        codesAsk(CODES_NEW);
        $still = codesLive(CODES_NEW);

        // As long to live and as many tries as a new one, or the page would tell who got none.
        expect($still?->id)->toBe($first?->id)->and($still?->code_hash)->toBe($first?->code_hash)
            ->and($still?->attempts)->toBe(0)->and($still?->expires_at->equalTo(now()->addMinutes(5)))->toBeTrue();
    });

    it('keeps a code alive for three lives of a code, counted from the first moment, and not longer', function (): void {
        codesAsk(CODES_NEW);
        $first = codesLive(CODES_NEW);
        preg_match('/\b(\d{6})\b/', (string) end($this->sms->handed)->body, $sent);
        MessageFixtures::parts(['code_new' => 1]);
        foreach (['PT4M', 'PT4M', 'PT2M'] as $wait) {
            $this->clock->advance($wait);
            codesAsk(CODES_NEW);
            expect(codesLive(CODES_NEW)?->id)->toBe($first?->id);
        }
        expect(codesLive(CODES_NEW)?->expires_at->equalTo($first?->created_at->addMinutes(15)))->toBeTrue();

        $this->clock->advance('PT1S');
        codesAsk(CODES_NEW);

        // The page meets the same as for a number that never had a code: a row that lives as long, and no code opens it.
        $now = codesLive(CODES_NEW);
        expect($now?->id)->not->toBe($first?->id)->and($now?->expires_at->equalTo(now()->addMinutes(5)))->toBeTrue()
            ->and(fn () => app(SignInFlow::class)->verifyCode(Surface::PatientWeb, CODES_NEW, $sent[1], new DeviceInfo('web', 'web', 'Chrome', null, null, [])))->toThrow(CodeProblem::class);
    });

    it('gives nobody more guesses at a code that is kept: the limit of the number holds above it', function (): void {
        codesAsk(CODES_NEW);
        preg_match('/\b(\d{6})\b/', (string) end($this->sms->handed)->body, $sent);
        $wrong = $sent[1] === '111111' ? '222222' : '111111';
        MessageFixtures::parts(['code_new' => 1]);
        $guess = fn (string $code) => $this->postJson('/api/v1/auth/otp/verify', ['phone' => CODES_NEW, 'code' => $code, 'purpose' => 'sign_in'])->status();

        $tried = [];
        foreach (range(1, 8) as $_) {
            $tried[] = $guess($wrong);
            codesAsk(CODES_NEW);
            expect(codesLive(CODES_NEW)?->attempts)->toBe(0);
        }

        expect(array_count_values($tried))->toBe([422 => 5, 429 => 3])->and($guess($sent[1]))->toBe(429);
    });

    it('leaves the same trace for the next step whether or not the number has a login', function (): void {
        MessageFixtures::parts(['code_new' => 0]);
        User::factory()->withPhone('+8801811000001')->create();

        expect(codesAsk('+8801811000001'))->toBe(codesAsk(CODES_NEW))
            ->and(codesLive('+8801811000001'))->not->toBeNull()->and(codesLive(CODES_NEW))->not->toBeNull();
    });
});

it('gives a number without a login one code an hour once the pot of the new numbers is nearly empty', function (): void {
    MessageFixtures::parts(['code_new' => 10, 'code_known' => 10]);
    foreach (range(1, 8) as $i) {
        codesAsk('+880191100001'.$i);
    }
    User::factory()->withPhone('+8801811000001')->create();
    foreach ([CODES_NEW, CODES_NEW, '+8801811000001', '+8801811000001'] as $phone) {
        codesAsk($phone);
    }
    expect(codesRows(CODES_NEW))->toBe(['code_new sent', 'code_new skipped person_limit'])
        ->and(codesRows('+8801811000001'))->toBe(['code_known sent', 'code_known sent']);

    $this->clock->advance('61 minutes');
    codesAsk(CODES_NEW);
    expect(codesRows(CODES_NEW))->toHaveCount(3)->and(codesRows(CODES_NEW)[2])->toBe('code_new sent');
});

describe('a device that was signed in with this login before', function (): void {
    it('has counts of its own, so a stranger who types the number all day shuts nobody out', function (string $limiter): void {
        MessageFixtures::setting("rate_limits.{$limiter}", ['per_device' => [1000, 60], 'per_ip' => [1000, 60], 'per_phone' => [3, 1440]]);
        [, $device] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
        foreach (range(1, 5) as $_) {
            $stranger = codesAsk('+8801811000002', surface: Surface::Console);
        }

        expect($stranger)->toBe('too_many_attempts');
        foreach (range(1, 3) as $_) {
            expect(codesAsk('+8801811000002', surface: Surface::Console, device: $device))->toBeNull();
        }
        // Its own count has an end too.
        expect(codesAsk('+8801811000002', surface: Surface::Console, device: $device))->toBe('too_many_attempts');
    })->with(['otp_send', 'otp_number_day']);

    it('gets its code from an empty pot', function (): void {
        MessageFixtures::parts(['code_known' => 0]);
        [, $device] = codesKnownDevice('+8801811000001', 'patient', Surface::PatientWeb);
        codesAsk('+8801811000001');
        codesAsk('+8801811000001', device: $device);

        expect(codesRows('+8801811000001'))->toBe(['code_known skipped day_limit', 'code_known sent']);
    });

    it('shares one hour and one day with every other device of the login, and with the login itself', function (string $limiter): void {
        MessageFixtures::setting("rate_limits.{$limiter}", ['per_device' => [1000, 60], 'per_ip' => [1000, 60], 'per_phone' => [3, 1440]]);
        [$doctor, $first] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
        $devices = [$first, codesMoreDevice($doctor, Surface::Console), codesMoreDevice($doctor, Surface::DoctorApp)];
        $surfaces = [Surface::Console, Surface::Console, Surface::DoctorApp];
        foreach ($devices as $i => $device) {
            expect(codesAsk('+8801811000002', surface: $surfaces[$i], device: $device))->toBeNull();
        }

        // A sign-in on one more device gives no more codes.
        foreach ([...$devices, codesMoreDevice($doctor, Surface::Console)] as $i => $device) {
            expect(codesAsk('+8801811000002', surface: $surfaces[$i] ?? Surface::Console, device: $device))->toBe('too_many_attempts');
        }
        expect(codesAsk('+8801811000002', 'phone_change_old', Surface::Console, $doctor))->toBe('too_many_attempts');
    })->with(['otp_send', 'otp_number_day']);

    it('has a count for each login of the number: one login of each kind, so never more than five counts', function (): void {
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
        $phone = '+8801811000002';
        $sent = 0;
        foreach (['doctor' => Surface::Console, 'patient' => Surface::PatientWeb, 'staff' => Surface::Admin, 'partner' => Surface::Admin] as $kind => $surface) {
            [$user, $device] = codesKnownDevice($phone, $kind, $surface);
            foreach ([$device, codesMoreDevice($user, $surface), null] as $asker) {
                $sent += codesAsk($phone, surface: $surface, device: $asker) === null ? 1 : 0;
            }
        }

        expect($sent)->toBe(5);
    });

    it('is proven by its token for this login, by nothing else', function (Closure $device): void {
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
        [$doctor, $own, $token] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
        codesAsk('+8801811000002', surface: Surface::Console);

        expect(codesAsk('+8801811000002', surface: Surface::Console, device: $device($doctor, $own, $token)))->toBe('too_many_attempts');
    })->with([
        'an invented install id' => [fn (User $doctor, DeviceInfo $own, string $token): DeviceInfo => new DeviceInfo('web', 'web', 'Chrome', null, hash('sha256', 'install-1', true), [])],
        'an invented token' => [fn (User $doctor, DeviceInfo $own, string $token): DeviceInfo => new DeviceInfo('web', 'web', 'Chrome', null, null, ['doctor' => str_repeat('A', 43)])],
        'the token of another login' => [fn (User $doctor, DeviceInfo $own, string $token): DeviceInfo => codesKnownDevice('+8801811000003', 'doctor', Surface::Console)[1]],
        'a device that was signed out from the list' => [function (User $doctor, DeviceInfo $own, string $token): DeviceInfo {
            DeviceSession::query()->where('user_id', $doctor->id)->update(['revoked_at' => now()]);

            return $own;
        }],
        'the token of another kind of login' => [fn (User $doctor, DeviceInfo $own, string $token): DeviceInfo => new DeviceInfo('web', 'web', 'Chrome', null, null, ['patient' => $token])],
    ]);

    it('is still known after it was signed out: that is where the next code is asked for', function (): void {
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
        [$doctor, $own] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
        DeviceSession::query()->where('user_id', $doctor->id)->update(['ended_at' => now()]);
        codesAsk('+8801811000002', surface: Surface::Console);

        expect(codesAsk('+8801811000002', surface: Surface::Console, device: $own))->toBeNull();
    });

    it('is asked for on the pages and in the app', function (): void {
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
        $user = User::factory()->withPhone('+8801811000001')->create()->refresh();
        $token = app(TrustDevice::class)->handle(DeviceSession::factory()->create(['user_id' => $user->id, 'app' => Surface::PatientApp->app()]));
        $body = ['phone' => '+8801811000001', 'purpose' => 'sign_in'];

        $this->postJson('/api/v1/auth/otp/request', $body)->assertStatus(202);
        $this->postJson('/api/v1/auth/otp/request', $body)->assertStatus(429);
        $this->postJson('/api/v1/auth/otp/request', $body + ['trust_token' => $token])->assertStatus(202);

        // Another login: the app and the website share the count of one.
        $other = User::factory()->withPhone('+8801811000004')->create()->refresh();
        $web = app(TrustDevice::class)->handle(DeviceSession::factory()->create(['user_id' => $other->id, 'app' => 'web', 'platform' => 'web']));
        $headers = ['X-Inertia' => 'true'];
        codesAsk('+8801811000004');
        $this->withHeaders($headers)->post('/app/sign-in/code', ['phone' => '+8801811000004'])->assertSessionHas('auth_problem');
        $this->withCookie('dorodi_device_patient', $web)->withHeaders($headers)->post('/app/sign-in/code', ['phone' => '+8801811000004'])->assertRedirect('/app/sign-in');
        $this->withCookie('dorodi_device_patient', $web)->withHeaders($headers)->post('/app/pin/forgot/code', ['phone' => '+8801811000004'])->assertSessionHas('auth_problem');
    });
});

describe('somebody who is signed in', function (): void {
    beforeEach(function (): void {
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [2, 1440]]);
        $this->user = User::factory()->withPhone('+8801811000001')->create()->refresh();
        codesAsk('+8801811000001');
        codesAsk('+8801811000001');
        expect(codesAsk('+8801811000001'))->toBe('too_many_attempts');
    });

    it('is counted by login for the own number, so no stranger uses up that count', function (string $purpose): void {
        $mine = fn (): ?string => codesAsk('+8801811000001', $purpose, user: $this->user);

        expect([$mine(), $mine(), $mine()])->toBe([null, null, 'too_many_attempts']);
    })->with(['the number changes' => ['phone_change_old'], 'two steps are switched on' => ['sign_in']]);

    it('is counted at the number for a number that is not the own one', function (): void {
        $other = User::factory()->withPhone('+8801811000009')->create()->refresh();
        $new = '+8801911000005';

        expect(codesAsk($new, 'phone_change_new', user: $this->user))->toBeNull()->and(codesAsk($new, 'phone_change_new', user: $other))->toBeNull()
            ->and(codesAsk($new, 'phone_change_new', user: $this->user))->toBe('too_many_attempts');
    });

    it('is recognised on the page of the security settings', function (): void {
        AccessFixtures::boot();
        FakeSmsGateway::bind();
        MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [2, 1440]]);
        $doctor = ApplyFixtures::doctor();
        $phone = '+8801811000002';
        $doctor->user->forceFill(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)])->save();
        codesAsk($phone, surface: Surface::Console);
        codesAsk($phone, surface: Surface::Console);
        ApplyFixtures::signIn($doctor);

        $this->from('/console/settings/security')->withHeaders(['X-Inertia' => 'true'])->post('/console/settings/two-step/code')
            ->assertStatus(303)->assertRedirect('/console/settings/security')->assertSessionMissing('auth_problem');
        expect(codesRows($phone))->toHaveCount(3);
    });
});

it('lets a doctor sign in on the known device while a stranger types the number, and not on a new one', function (): void {
    MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [10, 1440]]);
    [$doctor, $device] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
    foreach (range(1, 10) as $_) {
        expect(codesAsk('+8801811000002', surface: Surface::Console))->toBeNull();
    }
    $new = new DeviceInfo('web', 'web', 'Firefox on Linux', '203.0.113.10', null, []);
    expect(codesAsk('+8801811000002', surface: Surface::Console, device: $new))->toBe('too_many_attempts')
        ->and(codesAsk('+8801811000002', surface: Surface::Console, device: $device))->toBeNull();

    preg_match('/\b(\d{6})\b/', (string) end($this->sms->handed)->body, $code);
    $signedIn = app(SignInFlow::class)->verifyCode(Surface::Console, '+8801811000002', $code[1], $device);
    expect($signedIn->user?->id)->toBe($doctor->id);
});

it('lets only one of two requests of the same moment be the last one of a device', function (): void {
    MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [3, 1440]]);
    [, $device] = codesKnownDevice('+8801811000002', 'doctor', Surface::Console);
    $ask = fn (): ?string => codesAsk('+8801811000002', surface: Surface::Console, device: $device);
    $ask();
    $ask();
    // The other request counts between our look and our count.
    RateLimiter::swap(new class(Cache::store()) extends Counter
    {
        private bool $otherIsDue = true;

        public function increment($key, $decaySeconds = 60, $amount = 1)
        {
            if ($this->otherIsDue && str_contains((string) $key, 'otp_number_day')) {
                $this->otherIsDue = false;
                parent::increment($key, $decaySeconds, $amount);
            }

            return parent::increment($key, $decaySeconds, $amount);
        }
    });

    expect($ask())->toBe('too_many_attempts');
});

it('writes a number that ran into the limit of the day into the message log, once a day, masked', function (): void {
    MessageFixtures::setting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
    User::factory()->withPhone('+8801811000001')->create();
    foreach (['+8801811000001', CODES_NEW] as $phone) {
        foreach (range(1, 4) as $_) {
            codesAsk($phone);
        }
    }
    $rows = MessageLog::query()->where('reason', 'number_limit')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->status->toBe('skipped')->to_masked->toBe('*******001')->to_enc->toBeNull()->user_id->toBeNull()->template_key->toBe('otp.number_limit')
        // The row looks the same for a number with a login and one without.
        ->and(Arr::except($rows[0]->getAttributes(), ['id', 'to_hash', 'once_key']))->toBe(Arr::except($rows[1]->getAttributes(), ['id', 'to_hash', 'once_key']));

    $this->clock->advance('25 hours');
    codesAsk(CODES_NEW);
    codesAsk(CODES_NEW);
    expect(MessageLog::query()->where('reason', 'number_limit')->count())->toBe(3);
});

it('gives every request a key of its own', function (): void {
    Queue::fake();
    codesAsk(CODES_NEW);
    codesAsk(CODES_NEW);

    $keys = Queue::pushed(DeliverCode::class)->map(fn (DeliverCode $job): ?string => $job->key)->all();
    expect(array_filter($keys, fn (?string $key): bool => Str::isUuid($key)))->toHaveCount(2)->and($keys[0])->not->toBe($keys[1]);
});
