<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Website entries and their versions (plan-WP-09 decisions 40, 42 and 44; AD-39 pages, AD-40 posts; props of
 * types/admin-pages.d.ts CmsIndexPageProps and CmsEditPageProps). "New" makes the bn and the en entry of one slug, each
 * with version 1 (a legal entry starts as a legal draft). Every save is a new, immutable version n+1 of the version the
 * page showed (`basedOnVersion`); a save from an older page meets the UNIQUE (entry, version) and answers 409
 * stale_write. A saved draft never writes the entry row, so it leaves the row version (and an open order field) alone.
 * "Restore" copies an old version into a new one. Each write has its audit row. Who: admin.web_pages.edit (CE, ADM).
 */

const CMS_EDIT_KEYS = ['entry', 'sibling', 'draft', 'versions', 'canPublishAsFinal', 'canClearLegalDraft', 'actions'];

const CMS_EDIT_ENTRY_KEYS = ['id', 'kind', 'slug', 'locale', 'status', 'isLegalDraft', 'sort', 'version', 'publishedVersionNo', 'scheduledVersionNo', 'scheduledFor'];

const CMS_EDIT_ACTION_KEYS = ['saveVersion', 'publish', 'unpublish', 'legalDraft', 'order', 'uploadImage', 'history', 'back'];

const CMS_VERSION_ROW_KEYS = ['id', 'versionNo', 'editedBy', 'createdAt', 'isPublished', 'isScheduled', 'restoreUrl'];

const CMS_CELL_KEYS = ['entryId', 'status', 'title', 'isLegalDraft', 'scheduledFor', 'editUrl'];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('makes the bn and en entries of a new slug with version 1 each, and opens the editor in the staff language', function (): void {
    $user = SettingsFixtures::adminLogin(['CE']);

    $response = $this->post('/admin/cms/pages', ['kind' => 'legal', 'slug' => 'terms', 'titleBn' => 'শর্তাবলি', 'titleEn' => 'Terms']);

    $rows = DB::table('cms_entries')->where('slug', 'terms')->orderBy('locale')->get();
    $versions = DB::table('cms_entry_versions')->whereIn('entry_id', $rows->pluck('id'))->orderBy('title')->get();
    $opened = substr((string) $response->headers->get('Location'), -36);

    $response->assertStatus(303);
    expect($response->headers->get('Location'))->toContain('/admin/cms/entries/')
        ->and($opened)->toBeIn($rows->pluck('id')->all())
        ->and($rows->pluck('locale')->all())->toBe(['bn', 'en'])
        ->and($rows->pluck('status')->unique()->all())->toBe(['draft'])
        ->and($rows->pluck('is_legal_draft')->unique()->all())->toBe([true])
        ->and($rows->pluck('sort')->unique()->all())->toBe([0])
        ->and($versions->pluck('title')->all())->toBe(['Terms', 'শর্তাবলি'])
        ->and($versions->pluck('version')->unique()->all())->toBe([1])
        ->and($versions->pluck('edited_by')->unique()->all())->toBe([$user->id])
        ->and(json_decode((string) $versions[0]->blocks, true))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'cms.entry_created')->whereIn('subject_id', $rows->pluck('id'))->count())->toBe(2);
});

it('makes a page entry not a legal draft, and refuses a kind that is not of the list', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $this->post('/admin/cms/pages', ['kind' => 'service', 'slug' => 'video-consult', 'titleBn' => 'ভিডিও পরামর্শ', 'titleEn' => 'Video consult'])->assertStatus(303);
    $this->postJson('/admin/cms/pages', ['kind' => 'post', 'slug' => 'a-post', 'titleBn' => 'ক', 'titleEn' => 'A'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
    $this->postJson('/admin/cms/posts', ['kind' => 'page', 'slug' => 'a-page', 'titleBn' => 'ক', 'titleEn' => 'A'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
    $this->postJson('/admin/cms/posts', ['kind' => 'post', 'slug' => 'no-title', 'titleBn' => '', 'titleEn' => 'A'])->assertStatus(422)->assertJsonValidationErrors(['titleBn']);

    expect(DB::table('cms_entries')->where('slug', 'video-consult')->pluck('is_legal_draft')->unique()->all())->toBe([false])
        ->and(DB::table('cms_entries')->whereIn('slug', ['a-post', 'a-page', 'no-title'])->count())->toBe(0);
});

it('saves a draft as version n+1 with its editor, writes an audit row and leaves the entry row version alone', function (): void {
    $user = SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $rowVersion = ETag::of('cms_entries', $entry->id);

    $this->post("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry, basedOn: 1, title: 'About us'))->assertStatus(303);

    $version = DB::table('cms_entry_versions')->where('entry_id', $entry->id)->where('version', 2)->first();
    expect($version?->title)->toBe('About us')
        ->and($version?->summary)->toBe('A short summary.')
        ->and($version?->edited_by)->toBe($user->id)
        ->and(json_decode((string) $version?->seo, true))->toBe(['title' => 'Search title', 'description' => 'Search description.'])
        ->and(ETag::of('cms_entries', $entry->id))->toBe($rowVersion)
        ->and(DB::table('audit_logs')->where('action', 'cms.version_saved')->where('subject_id', $entry->id)->count())->toBe(1);
});

it('refuses a save from an older page as stale_write, and writes nothing', function (int $basedOn): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    CmsFixtures::version($entry);

    $this->postJson("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry, basedOn: $basedOn))
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'cms.version_saved')->count())->toBe(0);
})->with(['the version before the newest' => 1, 'a version that does not exist yet' => 5]);

it('sends an Inertia form back to its page with the stale_write words', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    CmsFixtures::version($entry);
    $page = "/admin/cms/entries/{$entry->id}";

    $response = $this->withHeaders(SettingsFixtures::inertia($page))->post("{$page}/versions", CmsFixtures::saveBody($entry, basedOn: 1));

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Redirect'))->toEndWith($page);
});

it('refuses a save without the version the page showed', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $body = CmsFixtures::saveBody($entry);
    unset($body['basedOnVersion']);

    $this->postJson("/admin/cms/entries/{$entry->id}/versions", $body)->assertStatus(422)->assertJsonValidationErrors(['basedOnVersion']);
});

it('restores an old version by copying it into a new one', function (): void {
    $user = SettingsFixtures::adminLogin(['ADM']);
    $entry = CmsFixtures::entry('page', 'about');
    $first = CmsFixtures::newest($entry);
    CmsFixtures::version($entry, ['title' => 'Second']);

    $this->post("/admin/cms/entries/{$entry->id}/restore/{$first->id}")->assertStatus(303);

    $third = DB::table('cms_entry_versions')->where('entry_id', $entry->id)->where('version', 3)->first();
    expect($third?->title)->toBe($first->title)
        ->and(json_decode((string) $third?->blocks, true))->toBe($first->blocks)
        ->and($third?->edited_by)->toBe($user->id)
        ->and(DB::table('cms_entry_versions')->where('id', $first->id)->value('title'))->toBe($first->title)
        ->and(DB::table('audit_logs')->where('action', 'cms.version_restored')->where('subject_id', $entry->id)->count())->toBe(1);
});

it('answers 404 for a restore of another entry\'s version, an unknown entry or a bad id', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $other = CmsFixtures::entry('page', 'contact-us');

    $this->post("/admin/cms/entries/{$entry->id}/restore/".CmsFixtures::newest($other)->id)->assertNotFound();
    $this->get('/admin/cms/entries/'.Str::uuid7())->assertNotFound();
    $this->get('/admin/cms/entries/not-an-id')->assertNotFound();
    expect(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(1);
});

it('serves the editor props of CmsEditPageProps', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    ['bn' => $bn, 'en' => $en] = CmsFixtures::pair('legal', 'privacy');
    $image = CmsFixtures::liveImage();
    $v1 = CmsFixtures::newest($en);
    CmsFixtures::publish($en, $v1);
    $v2 = CmsFixtures::version($en, ['blocks' => [CmsFixtures::paragraph('Two'), CmsFixtures::imageBlock($image->id, 'A clinic')]]);
    CmsFixtures::schedule($en, $v2, '2027-01-20 03:00:00+00');

    $page = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/cms/entries/{$en->id}")->assertOk();
    $props = $page->json('props');

    expect($page->json('component'))->toBe('admin/cms/edit')
        ->and(array_keys(array_intersect_key($props, array_flip(CMS_EDIT_KEYS))))->toEqualCanonicalizing(CMS_EDIT_KEYS)
        ->and(array_keys($props['entry']))->toEqualCanonicalizing(CMS_EDIT_ENTRY_KEYS)
        ->and($props['entry'])->toMatchArray([
            'id' => $en->id, 'kind' => 'legal', 'slug' => 'privacy', 'locale' => 'en', 'status' => 'published', 'isLegalDraft' => true,
            'sort' => 0, 'version' => ETag::of('cms_entries', $en->id), 'publishedVersionNo' => 1, 'scheduledVersionNo' => 2,
        ])
        ->and($props['entry']['scheduledFor'])->toStartWith('2027-01-20T09:00:00')
        ->and($props['sibling']['locale'])->toBe('bn')
        ->and($props['sibling']['entryId'])->toBe($bn->id)
        ->and($props['sibling']['editUrl'])->toEndWith("/admin/cms/entries/{$bn->id}")
        ->and($props['draft'])->toMatchArray(['versionNo' => 2, 'title' => $v2->title, 'seo' => ['title' => null, 'description' => null]])
        ->and($props['draft']['blocks'][1])->toMatchArray(['type' => 'image', 'fileId' => $image->id, 'alt' => 'A clinic', 'caption' => null])
        ->and($props['draft']['blocks'][1]['url'])->toEndWith("/media/{$image->id}")
        ->and(array_column($props['versions'], 'versionNo'))->toBe([2, 1])
        ->and(array_keys($props['versions'][0]))->toEqualCanonicalizing(CMS_VERSION_ROW_KEYS)
        ->and($props['versions'][0])->toMatchArray(['isPublished' => false, 'isScheduled' => true])
        ->and($props['versions'][1])->toMatchArray(['id' => $v1->id, 'isPublished' => true, 'isScheduled' => false])
        ->and($props['versions'][1]['restoreUrl'])->toEndWith("/admin/cms/entries/{$en->id}/restore/{$v1->id}")
        ->and($props['versions'][0]['editedBy'])->toBeString()->not->toBe('')
        ->and($props['canPublishAsFinal'])->toBeFalse()
        ->and($props['canClearLegalDraft'])->toBeFalse()
        ->and(array_keys($props['actions']))->toEqualCanonicalizing(CMS_EDIT_ACTION_KEYS)
        ->and($props['actions']['saveVersion'])->toEndWith("/admin/cms/entries/{$en->id}/versions")
        ->and($props['actions']['publish'])->toEndWith("/admin/cms/entries/{$en->id}/publish")
        ->and($props['actions']['unpublish'])->toEndWith("/admin/cms/entries/{$en->id}/unpublish")
        ->and($props['actions']['legalDraft'])->toEndWith("/admin/cms/entries/{$en->id}/legal-draft")
        ->and($props['actions']['order'])->toEndWith("/admin/cms/entries/{$en->id}/order")
        ->and($props['actions']['uploadImage'])->toEndWith('/admin/cms/images')
        ->and($props['actions']['history'])->toEndWith("/admin/cms/entries/{$en->id}/history")
        ->and($props['actions']['back'])->toEndWith('/admin/cms/pages');
});

it('offers Publish as final and the clear of a legal draft to ADM only, and no legal-draft action on other kinds', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $legal = CmsFixtures::entry('legal', 'terms');
    $post = CmsFixtures::entry('post', 'winter-cough');

    $legalProps = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/cms/entries/{$legal->id}")->assertOk()->json('props');
    $postProps = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/cms/entries/{$post->id}")->assertOk()->json('props');

    expect($legalProps['canPublishAsFinal'])->toBeTrue()
        ->and($legalProps['canClearLegalDraft'])->toBeTrue()
        ->and($postProps['canPublishAsFinal'])->toBeFalse()
        ->and($postProps['actions']['legalDraft'])->toBeNull()
        ->and($postProps['sibling'])->toBeNull()
        ->and($postProps['actions']['back'])->toEndWith('/admin/cms/posts');
});

it('lists one row per slug with both languages on AD-39, and only posts on AD-40', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    ['bn' => $bn, 'en' => $en] = CmsFixtures::pair('faq', 'payments');
    CmsFixtures::publish($en, CmsFixtures::newest($en));
    CmsFixtures::pair('page', 'about');
    CmsFixtures::pair('post', 'winter-cough');

    $pages = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/cms/pages')->assertOk();
    $props = $pages->json('props');
    $row = collect($props['entries']['data'])->firstWhere('slug', 'payments');

    expect($pages->json('component'))->toBe('admin/cms/index')
        ->and($props['type'])->toBe('pages')
        ->and($props['kinds'])->toBe(['page', 'faq', 'legal', 'service'])
        ->and($props['filters'])->toBe(['kind' => null, 'status' => null, 'q' => null])
        ->and($props['actions']['create'])->toEndWith('/admin/cms/pages')
        ->and($props['entries']['meta']['total'])->toBe(2)
        ->and(collect($props['entries']['data'])->pluck('slug')->sort()->values()->all())->toBe(['about', 'payments'])
        ->and(array_keys($row))->toEqualCanonicalizing(['slug', 'kind', 'sort', 'bn', 'en'])
        ->and(array_keys($row['bn']))->toEqualCanonicalizing(CMS_CELL_KEYS)
        ->and($row['bn'])->toMatchArray(['entryId' => $bn->id, 'status' => 'draft', 'title' => 'Title bn 1', 'isLegalDraft' => false, 'scheduledFor' => null])
        ->and($row['en'])->toMatchArray(['entryId' => $en->id, 'status' => 'published'])
        ->and($row['en']['editUrl'])->toEndWith("/admin/cms/entries/{$en->id}");

    $posts = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/cms/posts')->assertOk()->json('props');
    expect($posts['type'])->toBe('posts')
        ->and($posts['kinds'])->toBe(['post'])
        ->and(collect($posts['entries']['data'])->pluck('slug')->all())->toBe(['winter-cough'])
        ->and($posts['actions']['create'])->toEndWith('/admin/cms/posts');
});

it('filters the list by kind, status and words of the title or slug, and refuses a filter it does not have', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    ['en' => $en] = CmsFixtures::pair('faq', 'payments');
    CmsFixtures::publish($en, CmsFixtures::newest($en));
    CmsFixtures::pair('page', 'about');
    CmsFixtures::pair('service', 'lab-tests');
    $slugs = fn (string $query): array => collect($this->withHeaders(SettingsFixtures::inertia())->get("/admin/cms/pages?{$query}")->assertOk()->json('props.entries.data'))->pluck('slug')->sort()->values()->all();

    expect($slugs('filter[kind]=faq'))->toBe(['payments'])
        ->and($slugs('filter[status]=published'))->toBe(['payments'])
        ->and($slugs('filter[status]=draft'))->toBe(['about', 'lab-tests', 'payments'])
        ->and($slugs('filter[q]=lab'))->toBe(['lab-tests'])
        ->and($slugs('filter[q]=Title%20en'))->toBe(['about', 'lab-tests', 'payments'])
        ->and($slugs('filter[q]=%25'))->toBe([]);

    $this->getJson('/admin/cms/pages?filter[kind]=post')->assertStatus(422);
    $this->getJson('/admin/cms/pages?filter[colour]=red')->assertStatus(422);
});

it('opens the CMS to CE and ADM only', function (array $roles, int $status): void {
    $entry = CmsFixtures::entry('page', 'about');
    SettingsFixtures::adminLogin($roles);

    $this->get('/admin/cms/pages')->assertStatus($status);
    $this->get('/admin/cms/posts')->assertStatus($status);
    $this->get("/admin/cms/entries/{$entry->id}")->assertStatus($status);
    $this->postJson("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry))->assertStatus($status === 200 ? 303 : 403);
    $this->postJson('/admin/cms/pages', ['kind' => 'page', 'slug' => 'new-page', 'titleBn' => 'ক', 'titleEn' => 'A'])->assertStatus($status === 200 ? 303 : 403);
})->with([
    'CE' => [['CE'], 200],
    'ADM' => [['ADM'], 200],
    'OPS' => [['OPS'], 403],
    'ML' => [['ML'], 403],
    'FIN' => [['FIN'], 403],
]);

it('sends a guest to sign in', function (): void {
    $entry = CmsFixtures::entry('page', 'about');

    $this->get('/admin/cms/pages')->assertRedirect();
    $this->get("/admin/cms/entries/{$entry->id}")->assertRedirect();
    $this->post("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry))->assertRedirect();
    expect(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(1);
});
