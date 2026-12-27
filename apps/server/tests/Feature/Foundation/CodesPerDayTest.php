<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Cache\RateLimiter as Counter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

/*
 * plan-WP-15 decision 6: so many one-time codes to one number in 24 hours, all purposes and all addresses together. Counted
 * beside the short limit `otp_send`, before anything is read about the number, with the same words, so it tells nobody
 * whether an account exists.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    Queue::fake();
    $this->phone = '+8801712345678';
    dayCodesSetting('rate_limits.otp_send', ['per_device' => [100, 60], 'per_ip' => [100, 60], 'per_phone' => [100, 60]]);
});

function dayCodesSetting(string $key, mixed $value): void
{
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
}

/** Null: the code was asked for; else the refusal. */
function dayCodesAsk(string $phone, string $purpose = 'sign_in', Surface $surface = Surface::PatientWeb, ?User $user = null, ?CodePurpose $server = null): ?CodeProblem
{
    try {
        app(RequestCode::class)->handle($phone, $purpose, $surface, 'bn', $user, $server);
    } catch (CodeProblem $problem) {
        return $problem;
    }

    return null;
}

it('refuses the 11th code, whatever each one was for, with the words of the short limit', function (): void {
    User::factory()->withPhone($this->phone)->create();
    // Somebody signed in with another number: a login that asks for a code to its own number has a count of its own.
    $other = User::factory()->withPhone('+8801812345699')->create();
    $asks = [
        fn () => dayCodesAsk($this->phone), fn () => dayCodesAsk($this->phone, 'sign_up', Surface::PatientApp),
        fn () => dayCodesAsk($this->phone, 'pin_reset'), fn () => dayCodesAsk($this->phone, 'staff_sign_in', Surface::Console),
        fn () => dayCodesAsk($this->phone, 'sign_in', Surface::Admin), fn () => dayCodesAsk($this->phone, 'phone_change_new', user: $other),
        fn () => dayCodesAsk($this->phone, 'phone_change_new', user: $other), fn () => dayCodesAsk($this->phone, '', server: CodePurpose::DoctorSignUp),
        fn () => dayCodesAsk($this->phone), fn () => dayCodesAsk('01712-345678'),
    ];
    foreach ($asks as $ask) {
        expect($ask())->toBeNull();
        $this->clock->advance('2 hours');
    }

    $refused = dayCodesAsk($this->phone, 'pin_reset');
    expect($refused?->status)->toBe(429)->and($refused?->problemCode)->toBe('too_many_attempts')
        ->and($refused?->extensions['retry_after_seconds'])->toBe(4 * 3600)
        ->and(dayCodesAsk('+8801812345678'))->toBeNull();
    Queue::assertPushed(DeliverCode::class, 11);

    $this->clock->advance('4 hours 1 second');
    expect(dayCodesAsk($this->phone))->toBeNull();
});

it('counts one number over many addresses and devices', function (): void {
    foreach (range(1, 11) as $i) {
        $answers[] = $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])->withHeaders(['X-Device-Id' => "install-{$i}"])
            ->postJson('/api/v1/auth/otp/request', ['phone' => $this->phone, 'purpose' => 'sign_in'])->status();
    }

    expect(array_slice($answers, 0, 10))->each->toBeLessThan(300)->and($answers[10])->toBe(429);
});

it('answers the same whether an account exists, before anything is read about the number', function (): void {
    $known = '+8801812345678';
    User::factory()->withPhone($known)->create();
    dayCodesSetting('rate_limits.otp_number_day', ['per_phone' => [1, 1440]]);
    dayCodesAsk($known);
    dayCodesAsk($this->phone);

    $read = [];
    DB::listen(function ($query) use (&$read): void {
        $read[] = $query->sql;
    });
    $one = dayCodesAsk($known);
    $other = dayCodesAsk($this->phone);

    expect($one?->problemCode)->toBe('too_many_attempts')->and($one?->extensions)->toBe($other?->extensions)
        ->and(array_filter($read, fn (string $sql): bool => str_contains($sql, 'users') || str_contains($sql, 'otp_codes')))->toBe([]);
});

it('reads the setting at every request', function (): void {
    dayCodesSetting('rate_limits.otp_number_day', ['per_phone' => [2, 1440]]);
    dayCodesAsk($this->phone);
    dayCodesAsk($this->phone);
    expect(dayCodesAsk($this->phone))->not->toBeNull();

    dayCodesSetting('rate_limits.otp_number_day', ['per_phone' => [20, 1440]]);
    expect(dayCodesAsk($this->phone))->toBeNull();
});

it('does not use up the day with requests that the short limit refused', function (): void {
    dayCodesSetting('rate_limits.otp_send', ['per_device' => [100, 60], 'per_ip' => [100, 60], 'per_phone' => [1, 60]]);
    foreach (range(1, 30) as $_) {
        dayCodesAsk($this->phone);
    }
    $this->clock->advance('61 minutes');

    expect(dayCodesAsk($this->phone))->toBeNull();
});

it('lets only one of two requests of the same moment be the 10th', function (): void {
    foreach (range(1, 9) as $_) {
        dayCodesAsk($this->phone);
    }
    // The other request counts between our look and our count.
    $counter = new class(Cache::store()) extends Counter
    {
        public bool $otherIsDue = true;

        public function increment($key, $decaySeconds = 60, $amount = 1)
        {
            if ($this->otherIsDue && str_contains((string) $key, 'otp_number_day')) {
                $this->otherIsDue = false;
                parent::increment($key, $decaySeconds, $amount);
            }

            return parent::increment($key, $decaySeconds, $amount);
        }
    };
    RateLimiter::swap($counter);

    expect(dayCodesAsk($this->phone)?->problemCode)->toBe('too_many_attempts')->and($counter->otherIsDue)->toBeFalse();
});

it('has one way to send a code, so no request goes past the count', function (): void {
    $users = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/\bDeliverCode::dispatch|new DeliverCode\b/', (string) file_get_contents($file->getPathname())) === 1) {
            $users[] = $file->getFilename();
        }
    }

    expect($users)->toBe(['RequestCode.php']);
});
