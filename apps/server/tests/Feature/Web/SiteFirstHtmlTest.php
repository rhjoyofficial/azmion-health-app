<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decision 32: low data is on the <html> tag of the first HTML, beside large text. The style sheet swaps the web
 * fonts for the device's own on `html[data-low-data]`; if only the browser script set it, the fonts would already be
 * on their way. Every surface uses the same root view, so a signed-in surface is asked too.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    Route::middleware('web')->get('/_site-test/signed-in', fn () => Inertia::render('error', ['status' => 404]));
});

/** The opening <html> tag of an answer. */
function siteHtmlTag(string $html): string
{
    preg_match('/<html\b[^>]*>/', $html, $tag);

    return $tag[0] ?? '';
}

it('prints data-low-data on the html tag when low data is on, and only then', function (string $address, array $cookies, string $tag): void {
    $html = (string) $this->withUnencryptedCookies($cookies)->get($address)->assertOk()->getContent();

    expect(siteHtmlTag($html))->toBe($tag);
})->with([
    'a website page' => ['/bn'],
    'a page of the signed-in surfaces' => ['/_site-test/signed-in'],
])->with([
    'nothing chosen' => [[], '<html lang="bn" class="">'],
    'low data' => [['dorodi_low_data' => '1'], '<html lang="bn" class="" data-low-data>'],
    'low data switched off' => [['dorodi_low_data' => '0'], '<html lang="bn" class="">'],
    'low data and large text' => [['dorodi_low_data' => '1', 'dorodi_large_text' => '1'], '<html lang="bn" class="large-text" data-low-data>'],
    'a value nobody writes' => [['dorodi_low_data' => '"><script>'], '<html lang="bn" class="">'],
]);
