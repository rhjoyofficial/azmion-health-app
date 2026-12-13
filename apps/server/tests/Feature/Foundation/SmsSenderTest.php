<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\LogOnlySmsSender;
use App\Core\Notify\Sms\SampleSafeSmsSender;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\Sms\UnavailableSmsSender;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;

// plan-WP-07 decision 8, R27, K6: the log-only sender exists only on a developer PC with sample mode on; anywhere
// else no code is stored or shown, and a message to sample data never leaves the log.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
});

function codesSmsSampleMode(bool $on): void
{
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => json_encode($on)]);
    app(SettingsService::class)->forget(['system.sample_mode']);
}

/** The sender as the app would resolve it now (the binding decides at resolve time). */
function codesSmsResolved(): SmsSender
{
    return app(SmsSender::class);
}

/** A stand-in for a real SMS gateway bound in a later WP: records what it was asked to send. */
function codesSmsGateway(): SmsSender
{
    return new class implements SmsSender
    {
        /** @var list<array{string, string, string}> */
        public array $sent = [];

        public function available(): bool
        {
            return true;
        }

        public function send(string $to, string $body, string $templateKey): void
        {
            $this->sent[] = [$to, $body, $templateKey];
        }
    };
}

it('binds the log-only sender when APP_ENV is local or testing AND sample mode is on', function (string $environment): void {
    app()->detectEnvironment(fn (): string => $environment);

    $sender = codesSmsResolved();
    expect($sender->available())->toBeTrue();

    $sender->send('+8801712345678', 'Your Dorodi code is 123456.', 'otp.sign_in');
    $row = MessageLog::query()->sole();
    expect($row->channel)->toBe('sms')
        ->and($row->provider)->toBe('log_only')
        ->and($row->status)->toBe('logged')
        ->and($row->template_key)->toBe('otp.sign_in')
        ->and($row->to_masked)->toBe('*******678')
        ->and($row->to_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))
        ->and($row->body_enc)->toBe('Your Dorodi code is 123456.')
        ->and(DB::table('message_logs')->value('body_enc'))->not->toContain('123456')
        ->and($row->created_at->equalTo($this->clock->now()))->toBeTrue();
})->with(['local', 'testing']);

it('binds the unavailable sender everywhere else, whatever sample mode says', function (string $environment, bool $sample): void {
    app()->detectEnvironment(fn (): string => $environment);
    codesSmsSampleMode($sample);

    $sender = codesSmsResolved();

    expect($sender->available())->toBeFalse()
        ->and(fn () => $sender->send('+8801712345678', 'x', 'otp.sign_in'))->toThrow(SmsUnavailable::class)
        ->and(MessageLog::query()->count())->toBe(0);
})->with([
    'production, sample on' => ['production', true],
    'production, sample off' => ['production', false],
    'staging, sample on' => ['staging', true],
    'demo, sample on' => ['demo', true],
    'local, sample off' => ['local', false],
    'testing, sample off' => ['testing', false],
]);

it('answers a code request in production with 503 sms_unavailable and stores nothing (Proof: no code screen in production)', function (Surface $surface): void {
    app()->detectEnvironment(fn (): string => 'production');
    User::factory()->withPhone('+8801712345678')->kind($surface === Surface::Admin ? 'staff' : 'patient')->create();

    try {
        app(RequestCode::class)->handle('+8801712345678', 'sign_in', $surface);
        $this->fail('expected 503');
    } catch (CodeProblem $problem) {
        expect($problem->status)->toBe(503)->and($problem->problemCode)->toBe('sms_unavailable');
    }

    expect(OtpCode::query()->count())->toBe(0)->and(MessageLog::query()->count())->toBe(0);
})->with([Surface::PatientWeb, Surface::Admin]);

it('answers 503 as soon as sample mode is switched off, with no restart (read at resolve time)', function (): void {
    expect(codesSmsResolved()->available())->toBeTrue();

    codesSmsSampleMode(false);

    expect(fn () => app(RequestCode::class)->handle('+8801712345678', 'sign_in', Surface::PatientWeb))
        ->toThrow(CodeProblem::class, 'sms_unavailable')
        ->and(OtpCode::query()->count())->toBe(0);
});

it('falls back to the unavailable sender when the settings are not seeded yet (fail closed)', function (): void {
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->delete();
    app(SettingsService::class)->forget(['system.sample_mode']);

    expect(codesSmsResolved()->available())->toBeFalse();
});

it('sends every message to the sample block or to a sample user to the log only, even with a real gateway bound (R27, R15 of plan-WP-05)', function (): void {
    $gateway = codesSmsGateway();
    $sender = new SampleSafeSmsSender($gateway, app(LogOnlySmsSender::class));
    User::factory()->withPhone('+8801855555555')->create(['is_sample' => true]);

    $sender->send('+8801300000042', 'to the sample block', 'otp.sign_in');
    $sender->send('+8801300000000', 'to the first sample number', 'otp.sign_in');
    $sender->send('+8801855555555', 'to a sample user', 'security.new_sign_in');
    $sender->send('+8801712345678', 'to a real person', 'otp.sign_in');

    expect($gateway->sent)->toBe([['+8801712345678', 'to a real person', 'otp.sign_in']])
        ->and(MessageLog::query()->orderBy('id')->pluck('body_enc')->sort()->values()->all())
        ->toBe(['to a sample user', 'to the first sample number', 'to the sample block'])
        ->and(MessageLog::query()->pluck('provider')->unique()->all())->toBe(['log_only'])
        ->and($sender->available())->toBeTrue();
});

it('keeps the sample block exact: +88013000000NN only', function (): void {
    $gateway = codesSmsGateway();
    $sender = new SampleSafeSmsSender($gateway, app(LogOnlySmsSender::class));

    $sender->send('+8801300000100', 'outside the block', 'otp.sign_in');
    $sender->send('+8801300000999', 'outside the block too', 'otp.sign_in');

    expect($gateway->sent)->toHaveCount(2)->and(MessageLog::query()->count())->toBe(0);
});

it('wraps the bound sender in the sample guard, so the guard survives any later binding', function (): void {
    expect(codesSmsResolved())->toBeInstanceOf(SampleSafeSmsSender::class);

    app()->detectEnvironment(fn (): string => 'production');
    $sender = codesSmsResolved();
    expect($sender)->toBeInstanceOf(SampleSafeSmsSender::class)->and($sender->available())->toBeFalse();
});

it('never sends from the unavailable sender (fail closed default of Core)', function (): void {
    $sender = new UnavailableSmsSender;

    expect($sender->available())->toBeFalse()
        ->and(fn () => $sender->send('+8801712345678', 'x', 'otp.sign_in'))->toThrow(SmsUnavailable::class);
});
