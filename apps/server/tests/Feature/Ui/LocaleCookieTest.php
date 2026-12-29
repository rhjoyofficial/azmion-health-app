<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Core\Ui\UiPreferences;

/*
 * plan-WP-10 decision 6: one place makes the `locale` cookie, so the server's write and the script write of the website's
 * language link are the same cookie to a browser: same name, path, domain and SameSite, readable by the script.
 */

it('makes the locale cookie a script may overwrite, for a year', function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $cookie = UiPreferences::localeCookie('en');

    expect($cookie->getName())->toBe('locale')
        ->and($cookie->getValue())->toBe('en')
        ->and($cookie->isHttpOnly())->toBeFalse()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBe((new DateTimeImmutable('2028-01-15 06:00:00 UTC'))->getTimestamp());
});

it('keeps the cookie host-only and lax whatever the session cookie is set to', function (): void {
    config(['session.domain' => '.example.test', 'session.path' => '/app', 'session.same_site' => 'strict', 'session.http_only' => true]);
    $cookie = UiPreferences::localeCookie('bn');

    expect($cookie->getDomain())->toBeNull()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->isHttpOnly())->toBeFalse();
});

it('is Secure on an https request and not on a plain one, like the page the script writes from', function (): void {
    $plain = $this->from('/')->post('/locale', ['locale' => 'en']);
    $secure = $this->from('/')->post('https://localhost/locale', ['locale' => 'en']);
    $line = fn ($response): string => (string) collect($response->headers->all('set-cookie'))->first(fn (string $set): bool => str_starts_with($set, 'locale='));

    expect(strtolower($line($plain)))->toContain('locale=en')->not->toContain('secure')->not->toContain('httponly')
        ->and(strtolower($line($secure)))->toContain('; secure')->not->toContain('httponly');
});

it('makes a cookie only for a language the app has', function (): void {
    expect(fn () => UiPreferences::localeCookie('fr'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => UiPreferences::localeCookie(''))->toThrow(InvalidArgumentException::class);
});
