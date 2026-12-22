<?php

declare(strict_types=1);

use App\Modules\Web\Support\SiteRedirect;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decisions 8 and 9: every address the website gives out comes from a named route and the configured public
 * address, never from the request, and every address of a page starts with its language. The redirect of a refused list
 * carries only the parameters the list knows and the caller says have passed.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
});

it('gives the path and the full address of every page of the website', function (string $route, array $parameters, string $path): void {
    expect(SiteUrl::path($route, 'bn', $parameters))->toBe("/bn{$path}")
        ->and(SiteUrl::path($route, 'en', $parameters))->toBe("/en{$path}")
        ->and(SiteUrl::full($route, 'en', $parameters))->toBe(SiteFixtures::PUBLIC_URL."/en{$path}");
})->with([
    'home' => ['site.home', [], ''],
    'services' => ['site.services', [], '/services'],
    'questions' => ['site.faq', [], '/faq'],
    'blog' => ['site.blog', [], '/blog'],
    'blog, one topic, older' => ['site.blog', ['topic' => 'heart-care', 'cursor' => 'first-post'], '/blog?topic=heart-care&cursor=first-post'],
    'post' => ['site.blog.post', ['slug' => 'first-post'], '/blog/first-post'],
    'legal' => ['site.legal', [], '/legal'],
    'consent texts' => ['site.legal.consent', [], '/legal/consent'],
    'legal page' => ['site.legal.page', ['slug' => 'privacy'], '/legal/privacy'],
    'CMS page' => ['site.page', ['slug' => 'about'], '/about'],
    'doctors' => ['site.doctors', [], '/doctors'],
    'doctor' => ['site.doctors.show', ['doctor' => SiteFixtures::DOCTOR], '/doctors/'.SiteFixtures::DOCTOR],
]);

it('knows nothing of the request: a forged host changes no address', function (): void {
    Route::get('/_site-test/address', fn (): string => SiteUrl::path('site.blog', 'bn').' '.SiteUrl::full('site.blog', 'bn').' '.SiteUrl::file('/brand/x.png'));

    $answer = $this->withHeaders(['X-Forwarded-Host' => 'evil.example'])->get('http://evil.example/_site-test/address');

    expect($answer->getContent())->toBe('/bn/blog '.SiteFixtures::PUBLIC_URL.'/bn/blog '.SiteFixtures::PUBLIC_URL.'/brand/x.png');
});

it('refuses to make a page address that does not start with /bn or /en', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'another language' => [fn () => SiteUrl::path('site.home', 'ar')],
    'no language' => [fn () => SiteUrl::path('site.home', '')],
    'a language with a tail' => [fn () => SiteUrl::path('site.home', 'bn/../admin')],
    'the redirect of /' => [fn () => SiteUrl::path('home', 'bn')],
    'a route of another surface' => [fn () => SiteUrl::path('app.sign-in', 'bn')],
    'a slug that is a path' => [fn () => SiteUrl::path('site.page', 'bn', ['slug' => '../admin'])],
    'a slug that opens a query' => [fn () => SiteUrl::path('site.page', 'bn', ['slug' => 'about?next=x'])],
    'a full address of a path without a language' => [fn () => SiteUrl::absolute('/admin')],
    'a full address of another host' => [fn () => SiteUrl::absolute('//evil.example/bn')],
    'a full address that only starts like a language' => [fn () => SiteUrl::absolute('/bnx')],
]);

it('gives a page of another part of the product only when its route exists', function (): void {
    expect(SiteUrl::other('app.sign-in'))->toBe('/app/sign-in')
        ->and(SiteUrl::other('app.no-such-page'))->toBeNull();

    Route::get('/app/later/{doctor}', fn (): string => '')->name('app.later');
    Route::getRoutes()->refreshNameLookups();

    expect(SiteUrl::other('app.later', ['doctor' => SiteFixtures::DOCTOR]))->toBe('/app/later/'.SiteFixtures::DOCTOR);
});

it('sends / to an address that SiteUrl made', function (): void {
    $this->get('/')->assertRedirect(SiteFixtures::PUBLIC_URL.'/bn');
});

// ----- SiteRedirect -----

it('sends a refused list to the same list with the parameters that passed', function (string $route, array $passed, string $path): void {
    $answer = SiteRedirect::toList($route, 'bn', $passed);
    [$address, $query] = [...explode('?', (string) $answer->headers->get('Location'), 2), ''];
    parse_str($query, $sent);

    expect($answer->getStatusCode())->toBe(302)
        ->and($address)->toBe(SiteFixtures::PUBLIC_URL.$path)
        ->and($sent)->toEqual($passed)
        ->and($answer->headers->getCookies())->toBe([]);
})->with([
    'nothing passed' => ['site.doctors', [], '/bn/doctors'],
    'search and filters' => ['site.doctors', ['q' => 'হার্ট & care', 'filter' => ['speciality' => 'cardiology', 'fee_max' => 800]], '/bn/doctors'],
    'the blog keeps its topic' => ['site.blog', ['topic' => 'heart-care'], '/bn/blog'],
]);

it('drops every parameter the list does not know, and every value that is no single word or number', function (): void {
    $answer = SiteRedirect::toList('site.doctors', 'en', [
        'q' => ['x'], 'next' => 'https://evil.example', 'utm_source' => 'fb', 'cursor' => '', 'page' => 2,
        'filter' => ['language' => 'bn', 'sex' => ['female'], 'evil' => 'x', 'fee_min' => null],
    ]);
    $crooked = SiteRedirect::toList('site.doctors', 'en', ['filter' => 'x']);

    expect($answer->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.'/en/doctors?filter%5Blanguage%5D=bn')
        ->and($crooked->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.'/en/doctors');
});

it('redirects to a list only', function (): void {
    expect(fn () => SiteRedirect::toList('site.home', 'bn', []))->toThrow(InvalidArgumentException::class);
});

it('goes where the route says when the visitor claims to come from elsewhere', function (): void {
    Route::middleware('site')->get('{locale}/_site-test/refused', fn (Request $request, string $locale) => SiteRedirect::toList('site.blog', $locale, ['topic' => 'heart']));

    foreach ([[], SiteFixtures::visit()] as $headers) {
        $answer = $this->withHeaders([...$headers, 'Referer' => 'https://evil.example/x'])->get('http://evil.example/en/_site-test/refused?next=//evil.example');

        expect($answer->getStatusCode())->toBe(302)
            ->and($answer->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.'/en/blog?topic=heart')
            ->and($answer->headers->getCookies())->toBe([]);
    }
});
