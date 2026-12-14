<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Logging\AllowlistTap;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * The log scan (plan-WP-07 decision 40, spec/03 section 8.6, T04, T11): run a journey with the REAL file channel and
 * prove the log file holds none of the secrets the journey used. This file is the scaffold: the helper, and proofs
 * that the allow-list is wired into every channel. The lead plugs every sign-in journey of decision 26 in at step 4
 * with `logScanAssertClean(fn () => <journey>, [<code>, <PIN>, <ticket>, <trust token>, <API token>, <TOTP secret>,
 * <recovery code>, <full phone in each written form>])`.
 */

/**
 * Run $journey with the default log channel pointed at a fresh file (the real `single` driver, with the taps of the
 * `single` channel in config/logging.php), then assert the file holds none of $secrets. Returns the log text so a
 * test can also check what it should hold.
 *
 * @param  list<string>  $secrets
 */
function logScanAssertClean(Closure $journey, array $secrets): string
{
    $path = storage_path('logs/logscan-'.Str::uuid()->toString().'.log');
    config([
        'logging.channels.logscan' => array_merge(config('logging.channels.single'), ['path' => $path]),
        'logging.default' => 'logscan',
    ]);
    Log::forgetChannel('logscan');

    try {
        $journey();
        $text = is_file($path) ? (string) file_get_contents($path) : '';
    } finally {
        Log::forgetChannel('logscan');
        if (is_file($path)) {
            unlink($path);
        }
    }

    foreach ($secrets as $secret) {
        expect($secret)->not->toBe('');
        expect(str_contains($text, $secret))->toBeFalse("the log holds a secret: {$secret}");
    }

    return $text;
}

it('taps the allow-list into every channel in config/logging.php', function (): void {
    $missing = [];
    foreach (config('logging.channels') as $name => $channel) {
        if (! in_array(AllowlistTap::class, $channel['tap'] ?? [], true)) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBe([]);
});

it('writes no phone, PIN, code, ticket or token that a careless log call hands it', function (): void {
    $token = '9|'.Str::random(40);

    $text = logScanAssertClean(function () use ($token): void {
        Log::info('code sent to +8801712345678 for {phone}', [
            'request_id' => 'logscan-req-1',
            'phone' => '+8801712345678',
            'pin' => '482913',
            'code' => '135790',
            'ticket' => 'tkt-logscan-secret',
            'api_token' => $token,
        ]);
        Log::warning("bearer {$token} refused");
    }, ['8801712345678', '1712345678', '482913', '135790', 'tkt-logscan-secret', $token, Str::after($token, '|')]);

    expect($text)->toContain('logscan-req-1')
        ->and($text)->toContain('context_dropped');
});

it('writes a reported exception without the secret in its message', function (): void {
    logScanAssertClean(function (): void {
        report(new RuntimeException('PIN check failed for 01812345678 with token 5|'.str_repeat('Zx9', 14)));
    }, ['01812345678', '1812345678', str_repeat('Zx9', 14)]);
});

it('also cleans a channel used by name and a stack of channels', function (): void {
    $path = storage_path('logs/logscan-'.Str::uuid()->toString().'.log');
    config([
        'logging.channels.logscan_single' => array_merge(config('logging.channels.single'), ['path' => $path]),
        'logging.channels.logscan_stack' => array_merge(config('logging.channels.stack'), ['channels' => ['logscan_single']]),
    ]);

    try {
        Log::channel('logscan_stack')->info('stack to 01912345678', ['pin' => '246810']);
        Log::channel('logscan_single')->info('single to 01612345678', ['code' => '975310']);
        $text = (string) file_get_contents($path);
    } finally {
        Log::forgetChannel('logscan_stack');
        Log::forgetChannel('logscan_single');
        if (is_file($path)) {
            unlink($path);
        }
    }

    expect($text)->not->toContain('1912345678')
        ->and($text)->not->toContain('1612345678')
        ->and($text)->not->toContain('246810')
        ->and($text)->not->toContain('975310');
});

/** Forget the browser between two journeys of one test: signed out, empty session, no limiter counts. */
function logScanForget(): void
{
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    test()->flushSession();
    test()->flushHeaders();
    Cache::flush();
}

/** Every written form of a Bangladesh number: E.164, without the plus, the local 0-form and the bare 10 digits. @return list<string> */
function logScanPhoneForms(string $e164): array
{
    $national = substr($e164, 4);

    return [$e164, substr($e164, 1), '0'.$national, $national];
}

/**
 * plan-WP-07 step 4 "plug every journey into LogScanTest", decision 40: the real web and API journeys run with the
 * default channel captured to a file; afterwards no phone (any written form), PIN, code, ticket, bearer token or
 * trust token used on the way appears in any log record. Short numeric secrets (codes, PINs) are matched as whole
 * numbers, so a uuid that happens to hold the same six digits is not a false alarm.
 */
it('the sign-in journeys leave no phone, PIN, code, ticket, bearer token or trust token in the log', function (): void {
    FlowsFixtures::boot();
    $long = [];
    $short = [FlowsFixtures::PIN, FactorsFixtures::OTHER_PIN];
    $noteCode = function (string $phone) use (&$short): string {
        $code = (string) FlowsFixtures::code($phone);
        $short[] = $code;

        return $code;
    };
    $noteTicket = function () use (&$long): void {
        $ticket = session(RateLimits::SESSION_TICKET);
        if (is_string($ticket) && $ticket !== '') {
            $long[] = $ticket;
        }
    };

    $text = logScanAssertClean(function () use (&$long, &$short, $noteCode, $noteTicket): void {
        // 1. Web code + PIN sign-in on each surface; the trust cookie of the finished sign-in; then sign-out.
        foreach (['app' => ['PAT'], 'console' => ['DOC'], 'admin' => ['OPS']] as $prefix => $roles) {
            $user = $prefix === 'app' ? FlowsFixtures::patient() : FlowsFixtures::login($roles);
            $phone = (string) $user->phone_enc;
            array_push($long, ...logScanPhoneForms($phone));
            test()->post("/{$prefix}/sign-in/code", ['phone' => $phone])->assertRedirect("/{$prefix}/sign-in");
            test()->post("/{$prefix}/sign-in/verify", ['code' => $noteCode($phone)])->assertRedirect("/{$prefix}/sign-in/second-step");
            $noteTicket();
            $done = test()->post("/{$prefix}/sign-in/second-step", ['pin' => FlowsFixtures::PIN])->assertRedirect("/{$prefix}");
            $trust = $done->getCookie(Surface::trustCookie((string) $user->account_kind))?->getValue();
            expect($trust)->toBeString();
            $long[] = (string) $trust;
            test()->post('/sign-out')->assertRedirect("/{$prefix}/sign-in");
            logScanForget();
        }

        // 2. A wrong code, then a wrong PIN (web), on a patient.
        $user = FlowsFixtures::patient();
        $phone = (string) $user->phone_enc;
        array_push($long, ...logScanPhoneForms($phone));
        test()->post('/app/sign-in/code', ['phone' => $phone]);
        $right = $noteCode($phone);
        $wrong = $right === '193746' ? '193747' : '193746';
        $short[] = $wrong;
        test()->post('/app/sign-in/verify', ['code' => $wrong])->assertStatus(422);
        test()->post('/app/sign-in/verify', ['code' => $right])->assertRedirect('/app/sign-in/second-step');
        $noteTicket();
        test()->post('/app/sign-in/second-step', ['pin' => FactorsFixtures::OTHER_PIN])->assertStatus(422);

        // 3. Forgot PIN on the website (code, then a new PIN twice).
        logScanForget();
        test()->post('/app/pin/forgot/code', ['phone' => $phone])->assertRedirect('/app/pin/forgot');
        test()->post('/app/pin/forgot/verify', ['code' => $noteCode($phone)])->assertRedirect('/app/pin/forgot');
        $noteTicket();
        $newPin = '650493';
        $short[] = $newPin;
        test()->post('/app/pin/forgot/pin', ['pin' => $newPin, 'pin_confirmation' => $newPin])->assertRedirect();

        // 4. Signed in: step-up with the PIN, then a phone move request with both codes; the freeze link it sends.
        logScanForget();
        $mover = FlowsFixtures::patient();
        $old = (string) $mover->phone_enc;
        $new = FlowsFixtures::phone();
        array_push($long, ...logScanPhoneForms($old), ...logScanPhoneForms($new));
        test()->post('/app/sign-in/code', ['phone' => $old]);
        test()->post('/app/sign-in/verify', ['code' => $noteCode($old)]);
        test()->post('/app/sign-in/second-step', ['pin' => FlowsFixtures::PIN])->assertRedirect('/app');
        test()->post('/step-up', ['pin' => FlowsFixtures::PIN])->assertNoContent();
        test()->post('/app/settings/phone', ['phone' => $new])->assertRedirect();
        $noteTicket();
        $move = session('phone_change');
        expect($move['id'] ?? null)->toBeString();
        test()->post("/app/settings/phone/{$move['id']}/confirm", ['old_code' => $noteCode($old), 'new_code' => $noteCode($new)])->assertRedirect();
        expect($mover->refresh()->phone_enc)->toBe($new);
        $freeze = AccountsFlowsFixtures::freezeToken($old);
        expect($freeze)->toBeString();
        $long[] = (string) $freeze;
        test()->post('/sign-out');

        // 5. The app sign-in through the API (patient app and doctor app), the token used, then refused after logout.
        foreach (['patient' => FlowsFixtures::patient(), 'doctor' => FlowsFixtures::login(['DOC'])] as $app => $appUser) {
            logScanForget();
            $appPhone = (string) $appUser->phone_enc;
            array_push($long, ...logScanPhoneForms($appPhone));
            test()->postJson('/api/v1/auth/otp/request', ['phone' => $appPhone, 'app' => $app])->assertStatus(202);
            $verify = test()->postJson($app === 'doctor' ? '/api/v1/auth/staff/otp/verify' : '/api/v1/auth/otp/verify',
                ['phone' => $appPhone, 'code' => $noteCode($appPhone)])->assertOk();
            $long[] = (string) $verify->json('ticket');
            $signedIn = test()->postJson($app === 'doctor' ? '/api/v1/auth/two-factor/challenge' : '/api/v1/auth/pin/verify',
                ['ticket' => $verify->json('ticket'), 'pin' => FlowsFixtures::PIN])->assertOk()->assertJsonPath('next_step', 'signed_in');
            $token = (string) $signedIn->json('token');
            array_push($long, $token, Str::after($token, '|'), (string) $signedIn->json('trust_token'));
            app('auth')->forgetGuards();
            test()->getJson('/api/v1/me/permissions', ['Authorization' => "Bearer {$token}"])->assertOk();
            app('auth')->forgetGuards();
            test()->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$token}"])->assertSuccessful();
            app('auth')->forgetGuards();
            test()->getJson('/api/v1/me/permissions', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        }

        // 6. A sign-up ticket for a new number (API), so its ticket and number are scanned too.
        logScanForget();
        [$fresh, $signUpTicket] = AccountsFlowsFixtures::signUpTicket();
        array_push($long, ...logScanPhoneForms($fresh));
        $long[] = $signUpTicket;
        $short[] = (string) FlowsFixtures::code($fresh);

        // A known record at the end: proves the capture ran for the whole journey (the wrong code and the wrong PIN
        // above write their problem records too, today).
        Log::info('logscan journeys done', ['count' => count($long) + count($short)]);
    }, ['placeholder-never-logged']);

    expect($text)->toContain('logscan journeys done');
    foreach (array_unique(array_filter($long, fn (string $s): bool => strlen($s) >= 8)) as $secret) {
        expect(str_contains($text, $secret))->toBeFalse("the log holds a secret: {$secret}");
    }
    foreach (array_unique($short) as $secret) {
        expect(strlen($secret))->toBe(6)
            ->and(preg_match('/(?<![0-9])'.preg_quote($secret, '/').'(?![0-9])/', $text))->toBe(0, "the log holds a code or PIN: {$secret}");
    }
});

it('an expected refusal (wrong code, wrong PIN) is answered, not reported: no log record at all', function (): void {
    FlowsFixtures::boot();
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;

    $text = logScanAssertClean(function () use ($phone): void {
        test()->post('/app/sign-in/code', ['phone' => $phone])->assertRedirect('/app/sign-in');
        test()->post('/app/sign-in/verify', ['code' => '000000'])->assertRedirect('/app/sign-in');
        test()->post('/app/sign-in/verify', ['code' => (string) FlowsFixtures::code($phone)])->assertRedirect('/app/sign-in/second-step');
        test()->post('/app/sign-in/second-step', ['pin' => FactorsFixtures::OTHER_PIN])->assertRedirect();
    }, [$phone]);

    expect($text)->not->toContain('CodeProblem')
        ->and($text)->not->toContain('AuthProblem')
        ->and($text)->not->toContain('.ERROR');
});
