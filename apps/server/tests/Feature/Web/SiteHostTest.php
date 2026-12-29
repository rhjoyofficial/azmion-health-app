<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decision 9: nothing a visitor receives is built from the host of the request, and no redirect goes where
 * the request says. A forged Host in a page is harmless while nobody caches it, and a script of the attacker for every
 * visitor on the day somebody does. The check of trusted hosts (bootstrap/app.php) is off in the tests, on purpose.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** The whole answer: status line, every header, body. */
function siteWholeAnswer(TestResponse $response): string
{
    return $response->headers."\n".$response->getContent();
}

dataset('forged host', [
    'the Host header' => [fn (object $test, string $path, array $headers = []): TestResponse => $test->withHeaders($headers)->get('http://evil.example'.$path)],
    'X-Forwarded-Host through a trusted proxy' => [function (object $test, string $path, array $headers = []): TestResponse {
        config(['trustedproxy.proxies' => ['127.0.0.1']]);

        return $test->withHeaders([...$headers, 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'https'])->get($path);
    }],
]);

it('is a real plant: the application does believe the forged name', function (Closure $send): void {
    Route::get('/_site-test/host', fn (Request $request): string => $request->getHost());

    expect($send($this, '/_site-test/host')->getContent())->toBe('evil.example');
})->with('forged host');

it('never repeats a forged host, on any address of the website', function (Closure $send, string $address): void {
    expect(siteWholeAnswer($send($this, $address)))->not->toContain('evil.example');
})->with('forged host')->with([
    ...array_map(fn (array $page): string => $page[0], array_values(SiteFixtures::PAGES)),
    '/', '/bn/no-such-page', '/bn/a/b/c', '/no-such-page', '/sitemap.xml', '/robots.txt',
]);

it('loads scripts and styles from its own root, in the page and in the preload header', function (): void {
    $answer = $this->get('/bn')->assertOk();
    preg_match_all('#(?:src|href)="([^"]*/build/[^"]*)"#', (string) $answer->getContent(), $match);
    $links = (string) $answer->headers->get('Link');

    expect($match[1])->not->toBe([])
        ->and(array_filter($match[1], fn (string $address): bool => ! str_starts_with($address, '/build/')))->toBe([])
        ->and($links)->toContain('</build/')->not->toContain('://');
});

it('does the same on the signed-in surfaces', function (Closure $send): void {
    Route::middleware('web')->get('/_site-test/signed-in', fn () => Inertia\Inertia::render('error', ['status' => 404]));

    $answer = $send($this, '/_site-test/signed-in')->assertOk();

    expect((string) $answer->getContent())->toContain('src="/build/')->not->toContain('evil.example/build')
        ->and((string) $answer->headers->get('Link'))->not->toContain('evil.example');
})->with('forged host');

it('sends / to the configured address, not to the forged one', function (Closure $send): void {
    expect($send($this, '/')->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.'/bn');
})->with('forged host');

it('reloads an old page at the configured address, with the path and the query of the request', function (Closure $send): void {
    $answer = $send($this, '/bn/doctors?q=heart%20care', [...SiteFixtures::visit(), 'X-Inertia-Version' => 'an-older-build']);

    expect($answer->getStatusCode())->toBe(409)
        ->and($answer->headers->get('X-Inertia-Location'))->toBe(SiteFixtures::PUBLIC_URL.'/bn/doctors?q=heart%20care')
        ->and($answer->headers->get('X-Inertia-Version'))->toBe(SiteFixtures::visit()['X-Inertia-Version']);
})->with('forged host');

it('still sees a new build: the version is the hash of the build, not of an address', function (): void {
    $old = SiteFixtures::visit();
    $this->withHeaders($old)->get('/bn')->assertOk();

    SiteFixtures::build('b');

    $this->withHeaders($old)->get('/bn')->assertStatus(409);
});

it('sends nobody where a Referer, a parameter or a crooked path says', function (string $address): void {
    $answer = $this->withHeaders(['Referer' => 'https://evil.example/x'])->get($address);
    $location = (string) $answer->headers->get('Location');

    expect($location === '' || str_starts_with($location, SiteFixtures::PUBLIC_URL.'/'))->toBeTrue($location)
        ->and($location)->not->toContain('evil');
})->with(['/', '/?next=https://evil.example', '/?redirect=//evil.example', '/bn?return=https://evil.example', '//evil.example/%2e%2e', '/bn//evil.example']);

it('never answers an empty page with a redirect to the page the visitor says they came from', function (): void {
    Route::middleware('site')->get('/{locale}/_site-test/empty', fn (): string => '');

    $answer = $this->withHeaders([...SiteFixtures::visit(), 'Referer' => 'https://evil.example/x'])->get('/bn/_site-test/empty');

    expect($answer->getStatusCode())->toBe(200)->and($answer->headers->has('Location'))->toBeFalse();
});

it('keeps a crooked path on the configured host when the build is old', function (): void {
    $answer = $this->withHeaders([...SiteFixtures::visit(), 'X-Inertia-Version' => 'an-older-build'])->get('http://localhost//evil.example/x');

    expect((string) $answer->headers->get('X-Inertia-Location'))->toStartWith(SiteFixtures::PUBLIC_URL.'/');
});
