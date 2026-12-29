<?php

declare(strict_types=1);

use App\Core\Ui\UiPreferences;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;

/* plan-WP-10 decision 4: the language of a website page is the first part of its address, never a cookie. */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** @return list<string> the language of <html>, of the props and of the brand name */
function siteLanguageOf(TestResponse $response): array
{
    preg_match('#<html lang="([a-z]+)"#', (string) $response->getContent(), $match);
    $props = SiteFixtures::page($response)['props'];

    return [$match[1] ?? 'none', $props['prefs']['locale'], $props['brand']['name'] === $props['brand']['name_bn'] ? 'bn' : 'en'];
}

it('takes the language of the address, whatever the cookie says', function (string $address, ?string $cookie, string $language): void {
    if ($cookie !== null) {
        $this->withUnencryptedCookie('locale', $cookie);
    }

    expect(siteLanguageOf($this->get($address)->assertOk()))->toBe([$language, $language, $language]);
})->with([
    ['/bn', null, 'bn'], ['/en', null, 'en'], ['/bn', 'en', 'bn'], ['/en', 'bn', 'en'],
    ['/bn/about', 'en', 'bn'], ['/en/blog/first-post', 'bn', 'en'], ['/en/doctors', 'bn', 'en'],
]);

it('sets the application language too, so words from __() speak it', function (): void {
    Route::middleware('site')->get('/{locale}/_site-test/words', fn (): string => app()->getLocale());

    expect($this->withUnencryptedCookie('locale', 'bn')->get('/en/_site-test/words')->getContent())->toBe('en')
        ->and($this->withUnencryptedCookie('locale', 'en')->get('/bn/_site-test/words')->getContent())->toBe('bn');
});

it('ignores the default language settings on an address that names one', function (): void {
    SiteFixtures::setting('lang.patient_default', 'en');

    expect(siteLanguageOf($this->get('/bn')))->toBe(['bn', 'bn', 'bn']);
});

it('answers 404 for a language that is switched off, in a language that is on', function (string $address): void {
    SiteFixtures::setting('lang.enabled', ['bn']);

    expect(siteLanguageOf($this->withUnencryptedCookie('locale', 'en')->get($address)->assertNotFound()))->toBe(['bn', 'bn', 'bn']);
})->with(['/en', '/en/faq', '/en/doctors', '/en/about', '/en/a/b/c']);

it('answers 404 for a language it does not have', function (string $address): void {
    $this->get($address)->assertNotFound();
})->with(['/fr', '/BN', '/bn-BD', '/fr/faq']);

it('writes a 404 page in the language of its address when that names one, else by the cookie, else the default', function (string $address, ?string $cookie, string $language): void {
    if ($cookie !== null) {
        $this->withUnencryptedCookie('locale', $cookie);
    }

    expect(siteLanguageOf($this->get($address)->assertNotFound()))->toBe([$language, $language, $language]);
})->with([
    'named, unknown page' => ['/en/no-such-page', 'bn', 'en'],
    'named, no route' => ['/en/a/b/c', 'bn', 'en'],
    'named, no route, the other one' => ['/bn/a/b/c', 'en', 'bn'],
    'not named, cookie' => ['/no-such-page', 'en', 'en'],
    'not named, no cookie' => ['/no-such-page', null, 'bn'],
    'not named, a cookie that is no language' => ['/no-such-page', 'fr', 'bn'],
]);

it('sends / to the language of the cookie, else the patient default, and stores nothing', function (?string $cookie, string $default, array $enabled, string $target): void {
    SiteFixtures::setting('lang.patient_default', $default);
    SiteFixtures::setting('lang.enabled', $enabled);
    if ($cookie !== null) {
        $this->withUnencryptedCookie('locale', $cookie);
    }

    $answer = $this->get('/');

    expect($answer->getStatusCode())->toBe(302)
        ->and($answer->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.$target)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->has('ETag'))->toBeFalse();
})->with([
    'nothing chosen' => [null, 'bn', ['bn', 'en'], '/bn'],
    'the default is English' => [null, 'en', ['bn', 'en'], '/en'],
    'the cookie wins' => ['en', 'bn', ['bn', 'en'], '/en'],
    'a cookie that is no language' => ['//evil.example', 'bn', ['bn', 'en'], '/bn'],
    'a cookie for a language that is off' => ['en', 'bn', ['bn'], '/bn'],
    'the default is off' => [null, 'bn', ['en'], '/en'],
]);

it('reads the address language even when something asked for the language before, and only an enabled one', function (): void {
    $request = Request::create('/en');
    $preferences = UiPreferences::for($request);
    expect($preferences->locale())->toBe('bn');

    $request->attributes->set(UiPreferences::ADDRESS_LOCALE, 'en');
    expect($preferences->locale())->toBe('en')->and($preferences->toArray()['locale'])->toBe('en');

    $request->attributes->set(UiPreferences::ADDRESS_LOCALE, 'fr');
    expect($preferences->locale())->toBe('bn');
});
