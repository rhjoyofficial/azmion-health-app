<?php

declare(strict_types=1);

// Verifier round 2, N5 (plan-WP-07 R20, departure B-V1): the session payload stays encrypted unless SESSION_ENCRYPT is a
// real `false`. A line left empty in the env file (`SESSION_ENCRYPT=`) keeps the default, the same fail-safe rule as
// SESSION_SECURE_COOKIE.

/**
 * config/session.php read again with these environment values (null = not set), then the environment put back.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function n5SessionConfigWith(array $env): array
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

it('keeps the session encrypted for every SESSION_ENCRYPT value but a real false', function (?string $value, bool $encrypted): void {
    foreach (['production', 'staging', 'local', 'testing'] as $env) {
        expect(n5SessionConfigWith(['APP_ENV' => $env, 'SESSION_ENCRYPT' => $value])['encrypt'])->toBe($encrypted, "APP_ENV={$env}");
    }
})->with([
    'not set' => [null, true],
    'empty' => ['', true],
    'the word (empty)' => ['(empty)', true],
    'the word (null)' => ['(null)', true],
    'a word that is not a boolean' => ['off', true],
    'zero' => ['0', true],
    'true' => ['true', true],
    '(true)' => ['(true)', true],
    'false' => ['false', false],
    '(false)' => ['(false)', false],
]);
