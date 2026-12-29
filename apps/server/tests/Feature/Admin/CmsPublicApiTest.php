<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Actions\ReadLiveCms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The public CMS reads (plan-WP-09 decision 45, spec/05 M15): GET /api/v1/cms/pages/{slug}?locale= (kinds page, legal,
 * faq, service), GET /api/v1/cms/posts (cursor, newest live first) and GET /api/v1/cms/posts/{slug}. Live versions
 * only, the limiter `public`, a strong ETag (SHA-256 of the body) with 304, `draft` for a legal draft, snake_case and
 * no moment (plan-WP-10 lead decisions T3 and T8: `live_at` is the Dhaka day the live version went live, `changed_at` is
 * not sent), no session cookie, no `edited_by` and no internal id (an image block carries its public link, not a file
 * id; the cursor is the slug of the last post, T1). ReadLiveCms is the one reader; `sort` never leaves its queries.
 * Without `locale` the reader uses the admin setting `lang.patient_default`.
 */

const CMS_PUBLIC_PAGE_KEYS = ['kind', 'slug', 'locale', 'title', 'summary', 'blocks', 'seo', 'draft', 'live_at'];

const CMS_PUBLIC_POST_ROW_KEYS = ['slug', 'locale', 'title', 'summary', 'live_at'];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('answers a live page with exactly its public fields, the day it went live and no internal id', function (): void {
    $entry = CmsFixtures::entry('page', 'about', 'en', ['sort' => 7]);
    $image = CmsFixtures::liveImage();
    $version = CmsFixtures::version($entry, [
        'title' => 'About Dorodi', 'summary' => 'Who we are.',
        'blocks' => [CmsFixtures::paragraph('We care.'), CmsFixtures::imageBlock($image->id, 'Our team', 'Barguna, 2027')],
        'seo' => ['title' => 'About', 'description' => 'Who we are'],
        'created_at' => '2027-01-14 10:00:00.123456+00',
    ]);
    // 20:00 UTC on the 14th is the 15th in Dhaka.
    CmsFixtures::publish($entry, $version, '2027-01-14 20:00:00+00');

    $response = $this->getJson('/api/v1/cms/pages/about?locale=en');

    $response->assertOk();
    $body = $response->json();
    $raw = (string) $response->getContent();
    expect(array_keys($body))->toEqualCanonicalizing(CMS_PUBLIC_PAGE_KEYS)
        ->and($body)->toMatchArray([
            'kind' => 'page', 'slug' => 'about', 'locale' => 'en', 'title' => 'About Dorodi', 'summary' => 'Who we are.',
            'seo' => ['title' => 'About', 'description' => 'Who we are'], 'draft' => false,
            'live_at' => '2027-01-15',
        ])
        ->and($body['blocks'][0])->toBe(CmsFixtures::paragraph('We care.'))
        ->and(array_keys($body['blocks'][1]))->toEqualCanonicalizing(['type', 'url', 'alt', 'caption'])
        ->and($body['blocks'][1]['url'])->toEndWith("/media/{$image->id}")
        ->and($body['blocks'][1]['caption'])->toBe('Barguna, 2027')
        ->and($raw)->not->toContain($entry->id)
        ->and($raw)->not->toContain($version->id)
        ->and($raw)->not->toContain((string) $version->edited_by)
        ->and($raw)->not->toContain('edited_by')
        ->and($raw)->not->toContain('"sort"')
        ->and($response->headers->get('Set-Cookie'))->toBeNull();
});

it('answers 404 for a draft, an unpublished, an unknown or a post slug, and for a slug off the pattern', function (): void {
    CmsFixtures::entry('page', 'draft-page');
    $unpublished = CmsFixtures::entry('faq', 'old-faq');
    CmsFixtures::publish($unpublished, CmsFixtures::newest($unpublished));
    DB::table('cms_entries')->where('id', $unpublished->id)->update(['status' => 'draft']);
    $post = CmsFixtures::entry('post', 'a-post');
    CmsFixtures::publish($post, CmsFixtures::newest($post));
    $page = CmsFixtures::entry('service', 'lab-tests');
    CmsFixtures::publish($page, CmsFixtures::newest($page));

    foreach (['draft-page', 'old-faq', 'nothing-here', 'a-post', 'Lab_Tests'] as $slug) {
        $this->getJson("/api/v1/cms/pages/{$slug}?locale=en")->assertNotFound();
    }
    $this->getJson('/api/v1/cms/posts/lab-tests?locale=en')->assertNotFound();
    $this->getJson('/api/v1/cms/pages/lab-tests?locale=bn')->assertNotFound();
    $this->getJson('/api/v1/cms/pages/lab-tests?locale=en')->assertOk()->assertJsonPath('kind', 'service');
    $this->getJson('/api/v1/cms/posts/a-post?locale=en')->assertOk()->assertJsonPath('slug', 'a-post');
});

it('serves a due schedule that is not folded yet, with its time as live_at', function (): void {
    $entry = CmsFixtures::entry('faq', 'payments');
    CmsFixtures::publish($entry, CmsFixtures::newest($entry), '2027-01-10 05:00:00+00');
    $v2 = CmsFixtures::version($entry, ['title' => 'Payments, new']);
    CmsFixtures::schedule($entry, $v2, '2027-01-15 05:30:00+00');

    $live = app(ReadLiveCms::class)->page('payments', 'en');

    expect($live['title'] ?? null)->toBe('Payments, new')
        ->and($live['live_at']->utc()->format('Y-m-d H:i:s'))->toBe('2027-01-15 05:30:00')
        ->and($live['changed_at']->utc()->format('Y-m-d H:i:s.u'))->toBe($v2->created_at->utc()->format('Y-m-d H:i:s.u'))
        ->and($this->getJson('/api/v1/cms/pages/payments?locale=en')->json('live_at'))->toBe('2027-01-15');
});

it('sends a strong ETag and a 304 for a body the app already holds', function (): void {
    $entry = CmsFixtures::entry('page', 'about');
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));

    $first = $this->getJson('/api/v1/cms/pages/about?locale=en')->assertOk();
    $etag = (string) $first->headers->get('ETag');

    expect($etag)->toBe('"'.hash('sha256', (string) $first->getContent()).'"');
    $again = $this->getJson('/api/v1/cms/pages/about?locale=en', ['If-None-Match' => $etag]);
    $again->assertStatus(304);
    expect($again->getContent())->toBe('')
        ->and($again->headers->get('ETag'))->toBe($etag);

    CmsFixtures::publish($entry, CmsFixtures::version($entry, ['title' => 'Changed']));
    $changed = $this->getJson('/api/v1/cms/pages/about?locale=en', ['If-None-Match' => $etag])->assertOk();
    expect($changed->headers->get('ETag'))->not->toBe($etag)
        ->and($changed->json('title'))->toBe('Changed');

    $posts = $this->getJson('/api/v1/cms/posts?locale=en')->assertOk();
    $this->getJson('/api/v1/cms/posts?locale=en', ['If-None-Match' => (string) $posts->headers->get('ETag')])->assertStatus(304);
});

it('reads the language from the admin setting lang.patient_default when the app sends none, and refuses another language', function (): void {
    ['bn' => $bn, 'en' => $en] = CmsFixtures::pair('page', 'about');
    CmsFixtures::publish($bn, CmsFixtures::newest($bn));
    CmsFixtures::publish($en, CmsFixtures::newest($en));

    app(SettingsService::class)->asSystem()->set('lang.patient_default', 'bn', SettingScope::global(), 'Bangla first');
    $this->getJson('/api/v1/cms/pages/about')->assertOk()->assertJsonPath('locale', 'bn');

    app()->instance('request', Request::create('/'));
    app(SettingsService::class)->asSystem()->set('lang.patient_default', 'en', SettingScope::global(), 'English first');
    $this->getJson('/api/v1/cms/pages/about')->assertOk()->assertJsonPath('locale', 'en');

    $this->getJson('/api/v1/cms/pages/about?locale=fr')->assertStatus(422);
    $this->getJson('/api/v1/cms/posts?locale=fr')->assertStatus(422);
});

it('walks the posts newest live first with a cursor, and refuses a bad cursor or limit', function (): void {
    foreach (['one' => '2027-01-11', 'two' => '2027-01-12', 'three' => '2027-01-13', 'four' => '2027-01-14'] as $slug => $day) {
        $post = CmsFixtures::entry('post', "post-{$slug}");
        CmsFixtures::publish($post, CmsFixtures::newest($post), "{$day} 05:00:00+00");
    }
    CmsFixtures::entry('post', 'post-draft');

    $first = $this->getJson('/api/v1/cms/posts?locale=en&limit=3')->assertOk();
    $next = (string) $first->json('next_cursor');
    $second = $this->getJson('/api/v1/cms/posts?locale=en&limit=3&cursor='.urlencode($next))->assertOk();

    expect(array_keys($first->json()))->toEqualCanonicalizing(['data', 'next_cursor', 'has_more'])
        ->and(collect($first->json('data'))->pluck('slug')->all())->toBe(['post-four', 'post-three', 'post-two'])
        ->and($first->json('has_more'))->toBeTrue()
        ->and($next)->toBe('post-two')
        ->and(array_keys($first->json('data.0')))->toEqualCanonicalizing(CMS_PUBLIC_POST_ROW_KEYS)
        ->and($first->json('data.0.live_at'))->toBe('2027-01-14')
        ->and(collect($second->json('data'))->pluck('slug')->all())->toBe(['post-one'])
        ->and($second->json('has_more'))->toBeFalse()
        ->and($second->json('next_cursor'))->toBeNull();

    $this->getJson('/api/v1/cms/posts?locale=en&cursor=not-a-cursor')->assertStatus(422);
    $this->getJson('/api/v1/cms/posts?locale=en&cursor=post-draft')->assertStatus(422);
    $this->getJson('/api/v1/cms/posts?locale=bn&cursor=post-two')->assertStatus(422);
    $this->getJson('/api/v1/cms/posts?locale=en&limit=101')->assertStatus(422);
    $this->getJson('/api/v1/cms/posts?locale=en&limit=0')->assertStatus(422);
});

it('counts the reads against the limiter public', function (): void {
    $entry = CmsFixtures::entry('page', 'about');
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));
    app(SettingsService::class)->asSystem()->set('rate_limits.public', [2, 1], SettingScope::global(), 'Small window for the test');

    $this->getJson('/api/v1/cms/pages/about?locale=en')->assertOk();
    $this->getJson('/api/v1/cms/posts?locale=en')->assertOk();
    $refused = $this->getJson('/api/v1/cms/posts/nothing?locale=en');

    $refused->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull();
});
