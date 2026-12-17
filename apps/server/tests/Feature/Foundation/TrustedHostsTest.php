<?php

declare(strict_types=1);

use App\Core\Http\TrustedHosts;
use Illuminate\Http\Request;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N2, the wider host question (plan-WP-07 B-N2H, decided by the fix lead for the owner to overrule).
// Outside a developer PC and the tests the server answers only for its own names: the host of APP_URL and the hosts
// listed in TRUSTED_HOSTS. Any other Host header is refused (400, the framework's answer) wherever the request's address is read, so no
// redirect, page address or link is ever built from a name the caller chose. The framework's TrustHosts middleware
// does the work (it is off in `local` and in the tests by its own rule); this file switches the environment to
// production to see it act.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    config(['app.url' => 'https://dorodi.example', 'app.trusted_hosts' => ['api.dorodi.example']]);
});

afterEach(function (): void {
    // Symfony keeps the trusted hosts in a static: without this the next test of this process would inherit them.
    Request::setTrustedHosts([]);
});

it('trusts the host of APP_URL and the listed hosts, each as an exact name', function (): void {
    expect(TrustedHosts::patterns())->toBe(['^dorodi\.example$', '^api\.dorodi\.example$']);
});

it('drops every listed entry that is not a plain host name, and trusts nothing it cannot read', function (): void {
    config(['app.trusted_hosts' => ['', ' ', 'Api.Dorodi.Example', 'evil.example/path', 'https://evil.example', '*.dorodi.example', 'a b', '.*', 'evil.example:8443', "x\ny"]]);
    expect(TrustedHosts::patterns())->toBe(['^dorodi\.example$', '^api\.dorodi\.example$']);

    // A wrong APP_URL trusts no host at all: in production every request that reads its address is then refused.
    config(['app.url' => 'not an address', 'app.trusted_hosts' => []]);
    expect(TrustedHosts::patterns())->toBe([TrustedHosts::NOBODY]);
});

/** `trusted_hosts` of config/app.php read again with this TRUSTED_HOSTS value (null = not set), then the environment put back. */
function trustedHostsConfigWith(?string $value): mixed
{
    $name = 'TRUSTED_HOSTS';
    $saved = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
    if ($value === null) {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
    } else {
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    }
    try {
        return (require config_path('app.php'))['trusted_hosts'] ?? null;
    } finally {
        [$server, $env, $process] = $saved;
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        putenv($process === false ? $name : "{$name}={$process}");
    }
}

it('reads TRUSTED_HOSTS as a comma list in config/app.php; unset or empty lists nothing', function (): void {
    expect(trustedHostsConfigWith(null))->toBe([])
        ->and(trustedHostsConfigWith(''))->toBe([])
        ->and(trustedHostsConfigWith('api.dorodi.example, admin.dorodi.example ,'))->toBe(['api.dorodi.example', 'admin.dorodi.example']);
});

it('in production a page asked for under an unknown host is refused, and the known hosts are served', function (string $host, int $status): void {
    app()->detectEnvironment(fn (): string => 'production');

    expect($this->get("https://{$host}/app/sign-in")->status())->toBe($status);
})->with([
    'the host of APP_URL' => ['dorodi.example', 200],
    'a listed host' => ['api.dorodi.example', 200],
    'an unknown host' => ['evil.example', 400],
    'a subdomain that is not listed' => ['www.dorodi.example', 400],
    'a look-alike ending' => ['dorodi.example.evil.example', 400],
    'a look-alike start' => ['evildorodi.example', 400],
    'an IP address' => ['203.0.113.7', 400],
]);

it('in production an unknown host never reaches a redirect', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $answer = $this->get('https://evil.example/app');

    expect($answer->status())->toBe(400)
        ->and((string) $answer->headers->get('Location'))->not->toContain('evil.example');
});

it('on a developer PC and in the tests the check is off (the framework rule), so local tools keep working', function (string $environment): void {
    app()->detectEnvironment(fn (): string => $environment);

    expect($this->get('http://some-dev-box.test/app/sign-in')->status())->toBe(200);
})->with(['local', 'testing']);
