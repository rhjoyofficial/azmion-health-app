<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesSeo;

/*
 * plan-WP-10 decision 8: what a visitor may put into an address, and what becomes of it. A parameter no page knows is
 * ignored: it changes nothing on the page. A blog cursor that leads nowhere is dropped by a redirect that holds nothing of
 * the request. The parameters of the doctor list are in SiteDoctorInputTest (group B), of the videos in SiteVideosTest.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** Posts 1 to 12, the last the newest: two pages of the list. */
function siteInputPosts(): void
{
    foreach (range(1, 12) as $number) {
        SiteFixturesCms::live('post', "post-{$number}", at: sprintf('2027-01-%02d 05:00:00+00', $number));
    }
}

/** Status, address of the redirect and the body, without the one field that may differ (Inertia's own `url`). */
function siteInputAnswer(TestResponse $answer): array
{
    return [$answer->getStatusCode(), $answer->headers->get('Location'), SiteFixtures::withoutUrl($answer)];
}

// ----- parameters no page knows -----

it('shows the same page whatever stands behind the question mark', function (string $address, string $query): void {
    $plain = SiteFixtures::withoutUrl($this->get($address)->assertOk());
    $answer = $this->get("{$address}?{$query}")->assertOk();

    expect(SiteFixtures::withoutUrl($answer))->toBe($plain);
})->with(array_map(fn (array $page): string => $page[0], array_values(SiteFixtures::PAGES)))->with([
    'what advertisers add' => ['utm_source=facebook&fbclid=abc'],
    'markup' => ['ref=%3Cscript%3Ealert(1)%3C%2Fscript%3E%22%27'],
    'an address' => ['next=https%3A%2F%2Fevil.example&return=%2F%2Fevil.example'],
    'names a list elsewhere knows' => ['page=2&sort=-id&limit=9999&per_page=9999'],
    'the names of the parts of the path' => ['locale=en&slug=other&doctor=other&sitePath=other'],
    'lists, depth and a name no form sends' => ['a[b][c][]=1&_token=x&__proto__=y&%5B%5D=z'],
    'letters that are no letters' => ['x=%00%FF%FE&%FF=1'],
]);

it('puts no such parameter into the head, a link or a prop of an open website', function (string $address): void {
    SiteFixturesSeo::open();
    $answer = $this->get("{$address}?ref=typed-words&typed-name=1")->assertOk();
    $page = SiteFixtures::page($answer);

    expect(SiteFixtures::withoutUrl($answer))->not->toContain('typed-')
        ->and(json_encode($page['props'], JSON_THROW_ON_ERROR))->not->toContain('typed-');
})->with(array_map(fn (array $page): string => $page[0], array_values(SiteFixtures::PAGES)));

it('does not repeat a crooked path on the 404', function (string $path): void {
    $answer = $this->get($path)->assertNotFound();

    expect(SiteFixtures::withoutUrl($answer))->toBe(SiteFixtures::withoutUrl($this->get('/bn/no-such-page')->assertNotFound()));
})->with([
    '/bn/%3Cscript%3Ealert(1)%3C%2Fscript%3E', '/bn/blog/%22%3E%3Cimg%20src=x%3E', '/bn/legal/..%2F..%2Fetc', '/bn/faq/typed-words', '/bn/ABOUT', '/bn/about%0d%0aLocation:%20evil',
]);

// ----- the blog cursor -----

it('drops a cursor that is no slug, with a redirect that holds nothing of the request', function (string $cursor): void {
    siteInputPosts();
    config(['trustedproxy.proxies' => ['127.0.0.1']]);
    $forged = ['X-Forwarded-Host' => 'evil.example', 'Referer' => 'https://evil.example/x'];

    foreach ([$forged, [...$forged, ...SiteFixtures::visit()]] as $headers) {
        $answer = $this->withHeaders($headers)->get("http://evil.example/bn/blog?{$cursor}&next=https://evil.example");

        expect($answer->getStatusCode())->toBe(302)
            ->and($answer->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.'/bn/blog')
            ->and($answer->headers."\n".$answer->getContent())->not->toContain('evil')
            ->and($answer->headers->getCookies())->toBe([]);
    }
})->with([
    'the old form, right' => ['cursor='.rtrim(strtr(base64_encode('{"t":"2027-01-05T05:00:00.000000Z","id":"0193b6f2-7c1a-7000-8000-000000000001"}'), '+/', '-_'), '=')],
    'the old form, a number for the time' => ['cursor='.rtrim(strtr(base64_encode('{"t":5,"id":["x"]}'), '+/', '-_'), '=')],
    'a list' => ['cursor[]=post-3'],
    'a map' => ['cursor[slug]=post-3'],
    'empty' => ['cursor='],
    'no value' => ['cursor'],
    'a zero byte' => ['cursor=post%003'],
    'no letters' => ['cursor=%FF%FE'],
    'a line end' => ['cursor=post%0A3'],
    'upper case' => ['cursor=POST-3'],
    'Bangla' => ['cursor=%E0%A6%A6'],
    'an address' => ['cursor=https%3A%2F%2Fevil.example'],
    'SQL' => ['cursor=x%27%20OR%201%3D1--'],
    'longer than a slug' => ['cursor='.str_repeat('a', 81)],
    'far too long' => ['cursor='.str_repeat('a', 6000)],
    'the good one first, then a bad one' => ['cursor=post-3&cursor=%22'],
]);

it('says the same of every post that is not live here: nobody learns which slug exists', function (): void {
    siteInputPosts();
    CmsFixtures::entry('post', 'a-draft', 'bn');
    $tomorrow = CmsFixtures::entry('post', 'of-tomorrow', 'bn');
    CmsFixtures::schedule($tomorrow, CmsFixtures::newest($tomorrow), SiteFixturesCms::in('1 day'));
    SiteFixturesCms::live('post', 'only-english', 'en');
    $first = siteInputAnswer($this->get('/bn/blog?cursor=nothing-here'));

    expect(array_slice($first, 0, 2))->toBe([302, SiteFixtures::PUBLIC_URL.'/bn/blog']);
    // `about` is a page and `privacy` a legal text: live, but no post.
    foreach (['a-draft', 'of-tomorrow', 'only-english', 'about', 'privacy'] as $slug) {
        expect(siteInputAnswer($this->get("/bn/blog?cursor={$slug}")))->toBe($first, $slug);
    }
});

it('takes a good cursor whatever stands beside it, and carries only the cursor on', function (): void {
    siteInputPosts();
    SiteFixtures::setting('site.posts_per_page', 3);
    $props = SiteFixtures::page($this->get('/bn/blog?cursor=post-9&limit=9999&ref=typed-words')->assertOk())['props'];

    expect(array_column($props['posts'], 'href'))->toBe(['/bn/blog/post-8', '/bn/blog/post-7', '/bn/blog/post-6'])
        ->and($props['olderHref'])->toBe('/bn/blog?cursor=post-6')
        ->and($props['newestHref'])->toBe('/bn/blog');
});
