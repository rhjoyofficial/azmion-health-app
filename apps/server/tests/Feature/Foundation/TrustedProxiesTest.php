<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\FlowsFixtures;

// plan-WP-07 R18 (owner decision at verifier round 1): forwarded headers count only from a listed proxy. The list is
// TRUSTED_PROXIES (comma list, CIDR allowed) read through config('trustedproxy.proxies'); an empty list trusts none
// (fail closed). Trusted headers: X-Forwarded-For, -Proto and -Host. The client address then keys the rate limits
// (RateLimits `ip:` keys) and is the network stored in auth_events.ip.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** config/trustedproxy.php read again with this TRUSTED_PROXIES value (null = not set), then the environment put back. */
function trustedProxiesConfigWith(?string $value): mixed
{
    $saved = [$_SERVER['TRUSTED_PROXIES'] ?? null, $_ENV['TRUSTED_PROXIES'] ?? null, getenv('TRUSTED_PROXIES')];
    if ($value === null) {
        unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
        putenv('TRUSTED_PROXIES');
    } else {
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = $value;
        putenv("TRUSTED_PROXIES={$value}");
    }
    try {
        return (require config_path('trustedproxy.php'))['proxies'];
    } finally {
        [$server, $env, $process] = $saved;
        if ($server === null) {
            unset($_SERVER['TRUSTED_PROXIES']);
        } else {
            $_SERVER['TRUSTED_PROXIES'] = $server;
        }
        if ($env === null) {
            unset($_ENV['TRUSTED_PROXIES']);
        } else {
            $_ENV['TRUSTED_PROXIES'] = $env;
        }
        putenv($process === false ? 'TRUSTED_PROXIES' : "TRUSTED_PROXIES={$process}");
    }
}

/**
 * A web sign-in with a wrong PIN, sent from $remote with X-Forwarded-For $forwarded: [the otp_send per-IP count for
 * the caller address, the one for the forwarded address, the network of the pin_failed event].
 *
 * @return array{int, int, string}
 */
function trustedProxiesSignIn(object $test, string $remote, string $forwarded): array
{
    $user = FlowsFixtures::patient();
    // The fixtures resolved the scoped AuditContext with the test's first, empty request; in a real process it is
    // made per request. Forget it so the sign-in's own request is the one auth_events reads.
    app()->forgetScopedInstances();
    $test->withServerVariables(['REMOTE_ADDR' => $remote])->withHeader('X-Forwarded-For', $forwarded);
    FlowsFixtures::webSignIn($user, 'app', '000999');

    return [
        RateLimiter::attempts(md5('otp_send'.'ip:'.$remote)),
        RateLimiter::attempts(md5('otp_send'.'ip:'.$forwarded)),
        (string) DB::table('auth_events')->where('user_id', $user->id)->where('event', 'pin_failed')->value(DB::raw('ip::text')),
    ];
}

it('reads TRUSTED_PROXIES as a comma list with CIDR allowed; empty or unset trusts none', function (?string $value, array $proxies): void {
    expect(trustedProxiesConfigWith($value))->toBe($proxies);
})->with([
    'two entries' => ['10.0.0.5, 172.16.0.0/12', ['10.0.0.5', '172.16.0.0/12']],
    'stray commas' => [',10.0.0.5,,', ['10.0.0.5']],
    'empty' => ['', []],
    'unset' => [null, []],
]);

it('with an empty list X-Forwarded-For is ignored: the limits and auth_events use the caller address', function (): void {
    config(['trustedproxy.proxies' => []]);

    [$caller, $forwarded, $network] = trustedProxiesSignIn($this, '10.0.0.5', '203.0.113.77');

    expect($caller)->toBe(1)
        ->and($forwarded)->toBe(0)
        ->and($network)->toBe('10.0.0.0/24');
});

it('a listed proxy (CIDR) passes the client address on to the rate limits and auth_events.ip', function (): void {
    config(['trustedproxy.proxies' => ['10.0.0.0/8']]);

    [$caller, $forwarded, $network] = trustedProxiesSignIn($this, '10.0.0.5', '203.0.113.77');

    expect($caller)->toBe(0)
        ->and($forwarded)->toBe(1)
        ->and($network)->toBe('203.0.113.0/24');
});

it('X-Forwarded-For from a source that is not listed is ignored', function (): void {
    config(['trustedproxy.proxies' => ['192.0.2.10']]);

    [$caller, $forwarded, $network] = trustedProxiesSignIn($this, '10.0.0.5', '203.0.113.77');

    expect($caller)->toBe(1)
        ->and($forwarded)->toBe(0)
        ->and($network)->toBe('10.0.0.0/24');
});

it('trusts X-Forwarded-Proto and -Host from a listed proxy only', function (array $proxies, array $seen): void {
    config(['trustedproxy.proxies' => $proxies]);
    Route::middleware('web')->get('/_proxy-test', fn (Request $request): array => [$request->ip(), $request->getScheme(), $request->getHost()]);

    $answer = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.77', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'dorodi.example'])
        ->get('/_proxy-test')->assertOk();

    expect($answer->json())->toBe($seen);
})->with([
    'listed' => [['10.0.0.5'], ['203.0.113.77', 'https', 'dorodi.example']],
    'not listed' => [[], ['10.0.0.5', 'http', 'localhost']],
]);

it('ignores X-Forwarded-Port and -Prefix even from a listed proxy (only For, Proto and Host are trusted)', function (): void {
    config(['trustedproxy.proxies' => ['10.0.0.5']]);
    Route::middleware('web')->get('/_proxy-test', fn (Request $request): array => [$request->getPort(), $request->getBaseUrl()]);

    $answer = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'dorodi.example', 'X-Forwarded-Port' => '8443', 'X-Forwarded-Prefix' => '/evil'])
        ->get('/_proxy-test')->assertOk();

    expect($answer->json())->toBe([443, '']);
});
