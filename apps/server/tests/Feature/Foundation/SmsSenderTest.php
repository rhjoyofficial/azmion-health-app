<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeSmsGateway;

// plan-WP-07 decision 8, plan-WP-15 decision 4, R27, K6: a text is written down instead of sent only on a developer PC with sample
// mode on; anywhere else no code is stored or shown without a service, and a message to sample data never reaches one.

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

/** One text by the only way out. */
function codesSmsSend(string $to, string $body = 'Your Dorodi code is 123456.'): MessageState
{
    return app(Outbox::class)->code($to, $body, 'otp.sign_in', Pot::CodeKnown, (string) Str::uuid7());
}

it('writes a text down when APP_ENV is local or testing AND sample mode is on', function (string $environment): void {
    app()->detectEnvironment(fn (): string => $environment);

    expect(app(SmsSender::class)->available())->toBeTrue()->and(codesSmsSend('+8801712345678'))->toBe(MessageState::Logged);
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

it('has no service everywhere else, whatever sample mode says, and keeps no words', function (string $environment, bool $sample): void {
    app()->detectEnvironment(fn (): string => $environment);
    codesSmsSampleMode($sample);

    expect(app(SmsSender::class)->available())->toBeFalse()->and(codesSmsSend('+8801712345678'))->toBe(MessageState::Skipped)
        ->and(MessageLog::query()->sole())->reason->toBe('no_service')->body_enc->toBeNull();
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
    expect(app(SmsSender::class)->available())->toBeTrue();

    codesSmsSampleMode(false);

    expect(fn () => app(RequestCode::class)->handle('+8801712345678', 'sign_in', Surface::PatientWeb))
        ->toThrow(CodeProblem::class, 'sms_unavailable')
        ->and(OtpCode::query()->count())->toBe(0);
});

it('falls back to the unavailable sender when the settings are not seeded yet (fail closed)', function (): void {
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->delete();
    app(SettingsService::class)->forget(['system.sample_mode']);

    expect(app(SmsSender::class)->available())->toBeFalse();
});

it('writes every message to the sample block or to a sample user down only, even with a real service (R27, R15 of plan-WP-05)', function (): void {
    $sms = FakeSmsGateway::bind();
    User::factory()->withPhone('+8801855555555')->create(['is_sample' => true]);

    foreach (['+8801300000042' => 'to the sample block', '+8801300000000' => 'to the first sample number', '+8801855555555' => 'to a sample user', '+8801712345678' => 'to a real person'] as $to => $body) {
        codesSmsSend((string) $to, $body);
    }

    expect($sms->numbers())->toBe(['+8801712345678'])->and($sms->handed[0]->body)->toBe('to a real person')
        ->and(MessageLog::query()->where('provider', 'log_only')->pluck('body_enc')->sort()->values()->all())
        ->toBe(['to a sample user', 'to the first sample number', 'to the sample block'])
        ->and(app(SmsSender::class)->available())->toBeTrue();
});

it('neither sends nor writes down a message to sample data where no log may hold it', function (): void {
    $sms = FakeSmsGateway::bind();
    codesSmsSampleMode(false);

    expect(codesSmsSend('+8801300000042'))->toBe(MessageState::Skipped)->and($sms->handed)->toBe([])
        ->and(MessageLog::query()->sole())->reason->toBe('sample')->body_enc->toBeNull();
});

it('keeps the sample block exact: +88013000000NN only', function (): void {
    $sms = FakeSmsGateway::bind();
    codesSmsSend('+8801300000100', 'outside the block');
    codesSmsSend('+8801300000999', 'outside the block too');

    expect($sms->handed)->toHaveCount(2)->and(MessageLog::query()->where('provider', 'log_only')->count())->toBe(0);
});

describe('the name in SMS_GATEWAY', function (): void {
    it('of the practice service works on a developer PC only: elsewhere the app does not start', function (string $environment, bool $starts): void {
        config(['sms.gateway' => 'practice']);
        app()->detectEnvironment(fn (): string => $environment);

        $starts ? SmsBinding::register(app()) : expect(fn () => SmsBinding::register(app()))->toThrow(RuntimeException::class, 'allowed only in local and testing');
        if ($starts) {
            expect(codesSmsSend('+8801712345678'))->toBe(MessageState::Sent)->and(MessageLog::query()->sole())->provider->toBe('practice')->provider_ref->not->toBeNull();
            codesSmsSampleMode(false);
            expect(app(SmsSender::class)->available())->toBeFalse();
        }
    })->with([['local', true], ['testing', true], ['staging', false], ['demo', false], ['production', false]]);

    it('that nobody knows is found at the start, and the message tells no value', function (): void {
        config(['sms.gateway' => 'secret-typed-here-by-mistake']);

        try {
            SmsBinding::register(app());
            $this->fail('the app started');
        } catch (RuntimeException $refused) {
            expect($refused->getMessage())->toContain('SMS_GATEWAY')->not->toContain('secret');
        }
    });

    it('of a company is used everywhere', function (): void {
        $sms = new FakeSmsGateway;
        app()->instance('sms.test_company', $sms);
        config(['sms.gateway' => 'test_company', 'sms.services' => ['test_company' => 'sms.test_company']]);
        app()->detectEnvironment(fn (): string => 'production');
        SmsBinding::register(app());

        expect(codesSmsSend('+8801712345678'))->toBe(MessageState::Sent)->and($sms->numbers())->toBe(['+8801712345678'])
            ->and(MessageLog::query()->sole()->body_enc)->toBeNull();
    });
});
