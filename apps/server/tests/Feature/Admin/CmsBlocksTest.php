<?php

declare(strict_types=1);

use App\Core\Content\CmsBlockProblem;
use App\Core\Content\CmsBlocks;
use App\Core\Content\SafeHref;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Website content is structured blocks, never HTML (plan-WP-09 decision 39). Core\Content\CmsBlocks::validate() takes
 * a JSON list of blocks from the closed set (heading, paragraph, list, faq, callout, image, button, divider; a span is
 * {text, marks?: [bold|italic], href?}) and refuses anything else: an unknown block or key, a text over 5,000
 * characters or with a control character, more than 200 blocks, JSON over 256 KB, a bad href, an image id that
 * LiveCmsImage::find() does not return. It answers the normal form that is stored (marks in one order, empty parts
 * dropped, every href rebuilt). Core\Content\SafeHref is the href rule of review R22: no control, space, line
 * separator or bidi character anywhere, then exactly one of a site path, https:// with a host and no userinfo, mailto:
 * with an address, tel:; the server stores the rebuilt link, never the typed string.
 * Through the route (POST /admin/cms/entries/{entry}/versions) a refusal is a 422 on the field of the block, and no
 * version is written. Title 1 to 200, summary up to 500, SEO title up to 70 and description up to 160, all plain text.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** Runs the validator and gives "<path> <reason>", or "ok". */
function cmsBlocksProblem(mixed $blocks, ?Closure $live = null): string
{
    try {
        CmsBlocks::validate($blocks, $live);

        return 'ok';
    } catch (CmsBlockProblem $problem) {
        return "{$problem->path} {$problem->reason}";
    }
}

/**
 * jsonb hands object keys back in its own order, so a stored value is compared with its keys sorted at every level.
 * Lists keep their order, and the comparison stays strict (toBe).
 *
 * @param  array<array-key, mixed>  $value
 * @return array<array-key, mixed>
 */
function cmsBlocksKeysSorted(array $value): array
{
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(fn (mixed $item): mixed => is_array($item) ? cmsBlocksKeysSorted($item) : $item, $value);
}

it('accepts every block of the closed set and answers the normal form', function (): void {
    $image = CmsFixtures::liveImage();
    $blocks = [
        ['type' => 'heading', 'level' => 2, 'text' => 'Winter cough'],
        ['type' => 'heading', 'level' => 3, 'text' => 'At home'],
        ['type' => 'paragraph', 'spans' => [
            ['text' => 'Drink '],
            ['text' => 'warm water', 'marks' => ['italic', 'bold']],
            ['text' => ', read our ', 'marks' => []],
            ['text' => 'prices', 'href' => '/prices'],
        ]],
        ['type' => 'list', 'ordered' => true, 'items' => [[['text' => 'Rest']], [['text' => 'Call', 'href' => 'tel:+8801700000000']]]],
        ['type' => 'list', 'ordered' => false, 'items' => [[['text' => 'One']]]],
        ['type' => 'faq', 'question' => 'Is it free?', 'answer' => [['text' => 'Write to us', 'href' => 'mailto:help@example.com']]],
        ['type' => 'callout', 'tone' => 'warning', 'spans' => [['text' => 'Call 999 in an emergency.', 'marks' => ['bold']]]],
        ['type' => 'callout', 'tone' => 'info', 'spans' => [['text' => 'Open every day.']]],
        ['type' => 'image', 'fileId' => strtoupper($image->id), 'alt' => 'A doctor', 'caption' => ''],
        ['type' => 'button', 'label' => 'Book a doctor', 'href' => 'HTTPS://Example.COM/book?x=1#top'],
        ['type' => 'divider'],
    ];

    $normal = CmsBlocks::validate($blocks, fn (string $id): bool => LiveCmsImage::find($id) !== null);

    expect($normal)->toHaveCount(11)
        ->and($normal[2]['spans'])->toBe([
            ['text' => 'Drink '],
            ['text' => 'warm water', 'marks' => ['bold', 'italic']],
            ['text' => ', read our '],
            ['text' => 'prices', 'href' => '/prices'],
        ])
        ->and($normal[3])->toBe(['type' => 'list', 'ordered' => true, 'items' => [[['text' => 'Rest']], [['text' => 'Call', 'href' => 'tel:+8801700000000']]]])
        ->and($normal[8])->toBe(['type' => 'image', 'fileId' => $image->id, 'alt' => 'A doctor', 'caption' => null])
        ->and($normal[9])->toBe(['type' => 'button', 'label' => 'Book a doctor', 'href' => 'https://example.com/book?x=1#top'])
        ->and($normal[10])->toBe(['type' => 'divider'])
        ->and(CmsBlocks::imageIds($normal))->toBe([$image->id]);
});

it('refuses what is not a block of the closed set, naming the field', function (mixed $blocks, string $expected): void {
    expect(cmsBlocksProblem($blocks, fn (): bool => true))->toBe($expected);
})->with([
    'not a list' => [['a' => ['type' => 'divider']], ' not_list'],
    'a string' => ['<p>hello</p>', ' not_list'],
    'a block that is not an object' => [['divider'], '0 bad_value'],
    'an unknown block (html)' => [[['type' => 'html', 'html' => '<script>alert(1)</script>']], '0.type unknown_type'],
    'an unknown block (embed)' => [[['type' => 'embed', 'url' => 'https://example.com']], '0.type unknown_type'],
    'a block without a type' => [[['text' => 'x']], '0.type required'],
    'an unknown key in a block' => [[['type' => 'divider', 'style' => 'red']], '0.style unknown_key'],
    'an unknown key in a span' => [[['type' => 'paragraph', 'spans' => [['text' => 'x', 'onclick' => 'alert(1)']]]], '0.spans.0.onclick unknown_key'],
    'an unknown mark' => [[['type' => 'paragraph', 'spans' => [['text' => 'x', 'marks' => ['underline']]]]], '0.spans.0.marks.0 bad_value'],
    'heading level 1' => [[['type' => 'heading', 'level' => 1, 'text' => 'x']], '0.level bad_value'],
    'heading level 4' => [[['type' => 'heading', 'level' => 4, 'text' => 'x']], '0.level bad_value'],
    'heading level as text' => [[['type' => 'heading', 'level' => '2', 'text' => 'x']], '0.level bad_value'],
    'an empty heading' => [[['type' => 'heading', 'level' => 2, 'text' => '']], '0.text required'],
    'a paragraph without spans' => [[['type' => 'paragraph', 'spans' => []]], '0.spans required'],
    'a span without text' => [[['type' => 'paragraph', 'spans' => [['text' => '']]]], '0.spans.0.text required'],
    'a list without items' => [[['type' => 'list', 'ordered' => true, 'items' => []]], '0.items required'],
    'a list whose ordered is not true or false' => [[['type' => 'list', 'ordered' => 'yes', 'items' => [[['text' => 'x']]]]], '0.ordered bad_value'],
    'a callout of another tone' => [[['type' => 'callout', 'tone' => 'danger', 'spans' => [['text' => 'x']]]], '0.tone bad_value'],
    'a faq without a question' => [[['type' => 'faq', 'answer' => [['text' => 'x']]]], '0.question required'],
    'an image id that is not a uuid' => [[['type' => 'image', 'fileId' => '../etc/passwd', 'alt' => 'x', 'caption' => null]], '0.fileId image_not_live'],
    'a button without a link' => [[['type' => 'button', 'label' => 'Go']], '0.href required'],
    'a control character in a text' => [[['type' => 'paragraph', 'spans' => [['text' => "line one\nline two"]]]], '0.spans.0.text control_character'],
    'a NUL in a heading' => [[['type' => 'heading', 'level' => 2, 'text' => "a\0b"]], '0.text control_character'],
]);

it('holds the limits: 200 blocks, 5,000 characters a text, 256 KB of JSON', function (): void {
    $divider = ['type' => 'divider'];
    $longest = str_repeat('ক', 5000);

    expect(cmsBlocksProblem(array_fill(0, 200, $divider)))->toBe('ok')
        ->and(cmsBlocksProblem(array_fill(0, 201, $divider)))->toBe(' too_many_blocks')
        ->and(cmsBlocksProblem([CmsFixtures::paragraph($longest)]))->toBe('ok')
        ->and(cmsBlocksProblem([CmsFixtures::paragraph($longest.'ক')]))->toBe('0.spans.0.text too_long')
        // 60 texts of 5,000 letters each: every text and the block count are inside their limits, the whole is not.
        ->and(cmsBlocksProblem(array_fill(0, 60, CmsFixtures::paragraph(str_repeat('a', 5000)))))->toBe(' too_large');
});

it('refuses an image that is not a live original, and every image when nobody asks whether it is live', function (): void {
    $original = CmsFixtures::liveImage();
    $copy = ContentFixtures::fileRow('cms-variants/'.$original->id.'/w480');
    $other = ContentFixtures::fileRow('cms/other/{id}');
    $deleted = ContentFixtures::fileRow('cms/images/{id}', deleted: true);
    $logo = ContentFixtures::fileRow('brand/{id}');
    $live = fn (string $id): bool => LiveCmsImage::find($id) !== null;

    expect(cmsBlocksProblem([CmsFixtures::imageBlock($original->id)], $live))->toBe('ok');
    foreach ([$copy, $other, $deleted, $logo, (string) Str::uuid7()] as $id) {
        expect(cmsBlocksProblem([CmsFixtures::paragraph(), CmsFixtures::imageBlock($id)], $live))->toBe('1.fileId image_not_live');
    }
    expect(cmsBlocksProblem([CmsFixtures::imageBlock($original->id)]))->toBe('0.fileId image_not_live');
});

it('refuses every link trick of review R22', function (string $href): void {
    expect(SafeHref::rebuild($href))->toBeNull()
        ->and(cmsBlocksProblem([['type' => 'button', 'label' => 'Go', 'href' => $href]]))->toBe('0.href bad_href');
})->with([
    'tab inside a path' => "/\t/x",
    'line feed inside a path' => "/\n/x",
    'carriage return inside a path' => "/\r/x",
    'a leading space' => ' //x',
    'a backslash path' => '/\\x',
    'a backslash after the host' => 'https://example.com\\@evil.example',
    'protocol-relative' => '//evil.example',
    'userinfo' => 'https://a@b',
    'userinfo with a password' => 'https://user:pass@example.com/',
    'javascript in mixed case' => 'JaVaScRiPt:alert(1)',
    'javascript after a space' => ' javascript:alert(1)',
    'a data link' => 'data:text/html,x',
    'plain http' => 'http://example.com',
    'https with no host' => 'https:///path',
    'https with a bare word host' => 'https://intranet',
    'a right-to-left override' => "/prices\u{202E}",
    'a left-to-right mark' => "https://example.com/\u{200E}x",
    'a line separator' => "/a\u{2028}b",
    'a no-break space' => "/a\u{00A0}b",
    'a DEL character' => "/a\x7Fb",
    'a mailto without an address' => 'mailto:nobody',
    'a mailto with a header' => 'mailto:help@example.com?bcc=all@example.com',
    'a tel with letters' => 'tel:call-me',
    'a tel too short' => 'tel:12',
    'a relative path' => 'prices',
    'empty' => '',
    'a vbscript link' => 'vbscript:msgbox(1)',
    'a file link' => 'file:///etc/passwd',
]);

it('keeps a good link in its rebuilt form', function (string $typed, string $stored): void {
    expect(SafeHref::rebuild($typed))->toBe($stored);
})->with([
    'a site path' => ['/prices', '/prices'],
    'the site root' => ['/', '/'],
    'a path with a query and a fragment' => ['/doctors?speciality=child#list', '/doctors?speciality=child#list'],
    'https, scheme and host lowered' => ['HTTPS://Example.COM/Book', 'https://example.com/Book'],
    'https with a port' => ['https://example.com:8443/a', 'https://example.com:8443/a'],
    'https with no path' => ['https://example.com', 'https://example.com'],
    'Bangla in a path, percent-encoded' => ['/খবর', '/%E0%A6%96%E0%A6%AC%E0%A6%B0'],
    'a quote in a query, percent-encoded' => ['/search?q="x"', '/search?q=%22x%22'],
    'mailto' => ['mailto:help@example.com', 'mailto:help@example.com'],
    'MAILTO in capitals' => ['MAILTO:Help@Example.com', 'mailto:Help@Example.com'],
    'tel with a plus' => ['tel:+8801700000000', 'tel:+8801700000000'],
    'a short code' => ['tel:16263', 'tel:16263'],
    'tel with dashes' => ['tel:+880-1700-000000', 'tel:+880-1700-000000'],
]);

it('refuses a bad block through the route with a 422 on its field, and writes no version', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $bad = [CmsFixtures::paragraph(), ['type' => 'paragraph', 'spans' => [['text' => 'click', 'href' => 'JaVaScRiPt:alert(1)']]]];

    $response = $this->postJson("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry, $bad));

    $response->assertStatus(422)->assertJsonValidationErrors(['blocks.1.spans.0.href']);
    expect($response->json('errors')['blocks.1.spans.0.href'][0])->toBe(Words::get('admin_cms.error.block.bad_href'))
        ->and(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(1);
});

it('stores the rebuilt link and the normal form through the route, and drops the url the editor shows a picture with', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $image = CmsFixtures::liveImage();
    $blocks = [
        ['type' => 'paragraph', 'spans' => [['text' => 'See ', 'marks' => []], ['text' => 'this', 'href' => 'HTTPS://Example.com/a']]],
        // The editor keeps the picture's link next to its id for the preview (CmsBlock image in admin-pages.d.ts).
        ['type' => 'image', 'fileId' => $image->id, 'url' => 'https://evil.example/x.png', 'alt' => 'A doctor', 'caption' => 'At the clinic'],
    ];

    $this->postJson("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry, $blocks))->assertStatus(303);

    $stored = json_decode((string) DB::table('cms_entry_versions')->where('entry_id', $entry->id)->where('version', 2)->value('blocks'), true);
    expect($stored)->toBeArray()
        ->and(cmsBlocksKeysSorted($stored))->toBe(cmsBlocksKeysSorted([
            ['type' => 'paragraph', 'spans' => [['text' => 'See '], ['text' => 'this', 'href' => 'https://example.com/a']]],
            ['type' => 'image', 'fileId' => $image->id, 'alt' => 'A doctor', 'caption' => 'At the clinic'],
        ]));
});

it('refuses a title, summary or SEO text outside its limits or with a control character', function (array $change, string $field): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');

    $this->postJson("/admin/cms/entries/{$entry->id}/versions", [...CmsFixtures::saveBody($entry), ...$change])
        ->assertStatus(422)->assertJsonValidationErrors([$field]);
    expect(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(1);
})->with([
    'an empty title' => [['title' => ''], 'title'],
    'a title of 201 characters' => [['title' => str_repeat('a', 201)], 'title'],
    'a title with a line feed' => [['title' => "Two\nlines"], 'title'],
    'a summary of 501 characters' => [['summary' => str_repeat('a', 501)], 'summary'],
    'a summary with a tab' => [['summary' => "a\tb"], 'summary'],
    'an SEO title of 71 characters' => [['seo' => ['title' => str_repeat('a', 71), 'description' => null]], 'seo.title'],
    'an SEO description of 161 characters' => [['seo' => ['title' => null, 'description' => str_repeat('a', 161)]], 'seo.description'],
    'an unknown SEO key' => [['seo' => ['title' => null, 'description' => null, 'robots' => 'noindex']], 'seo'],
    'blocks that are not a list' => [['blocks' => 'hello'], 'blocks'],
]);

it('accepts a title of 200 characters, a summary of 500, an SEO title of 70 and description of 160', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about');
    $body = [
        ...CmsFixtures::saveBody($entry),
        'title' => str_repeat('ক', 200), 'summary' => str_repeat('a', 500),
        'seo' => ['title' => str_repeat('a', 70), 'description' => str_repeat('a', 160)],
    ];

    $this->postJson("/admin/cms/entries/{$entry->id}/versions", $body)->assertStatus(303);

    $version = DB::table('cms_entry_versions')->where('entry_id', $entry->id)->where('version', 2)->first();
    expect($version?->title)->toBe(str_repeat('ক', 200))
        ->and(json_decode((string) $version?->seo, true))->toBe(['title' => str_repeat('a', 70), 'description' => str_repeat('a', 160)]);
});
