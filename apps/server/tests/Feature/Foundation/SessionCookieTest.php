<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 27 (verifier round 1, MEDIUM): the session cookie and XSRF-TOKEN are Secure outside local and
// testing even when SESSION_SECURE_COOKIE is not set (the same rule as the trust cookie), the session cookie is
// HttpOnly, both are SameSite=Lax; the session payload is encrypted by default (R20).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/**
 * config/session.php read again with these environment values (null = not set), then the environment put back.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function sessionCookieConfigWith(array $env): array
{
    $saved = [];
    foreach ($env as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }
    }
    try {
        return require config_path('session.php');
    } finally {
        foreach ($saved as $name => [$server, $envValue, $process]) {
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
            if ($envValue === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envValue;
            }
            putenv($process === false ? $name : "{$name}={$process}");
        }
    }
}

it('defaults the session cookie to Secure outside local and testing, and the payload to encrypted', function (string $env, bool $secure): void {
    $config = sessionCookieConfigWith(['APP_ENV' => $env, 'SESSION_SECURE_COOKIE' => null, 'SESSION_ENCRYPT' => null]);

    expect($config['secure'])->toBe($secure)
        ->and($config['encrypt'])->toBeTrue()
        ->and($config['http_only'])->toBeTrue()
        ->and($config['same_site'])->toBe('lax');
})->with([
    'production' => ['production', true],
    'staging' => ['staging', true],
    'local' => ['local', false],
    'testing' => ['testing', false],
]);

it('lets SESSION_SECURE_COOKIE say it outright', function (): void {
    expect(sessionCookieConfigWith(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true'])['secure'])->toBeTrue();
});

it('with the production config the session cookie and XSRF-TOKEN carry Secure and SameSite=Lax, the session cookie HttpOnly', function (): void {
    config(['session' => sessionCookieConfigWith(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => null])]);

    $cookies = collect($this->get('/app/sign-in')->assertOk()->headers->getCookies())
        ->keyBy(fn (Cookie $cookie): string => $cookie->getName());
    $session = $cookies->get((string) config('session.cookie'));
    $xsrf = $cookies->get('XSRF-TOKEN');

    expect($session)->toBeInstanceOf(Cookie::class)
        ->and($xsrf)->toBeInstanceOf(Cookie::class)
        ->and($session->isSecure())->toBeTrue()
        ->and($xsrf->isSecure())->toBeTrue()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe(Cookie::SAMESITE_LAX)
        ->and($xsrf->getSameSite())->toBe(Cookie::SAMESITE_LAX);
});
