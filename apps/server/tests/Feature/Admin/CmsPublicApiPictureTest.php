<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * A picture that was taken back is taken back everywhere (plan-WP-10 lead decision T7, repair R4-L2): the website already
 * sends no address, no alt text and no caption of it (SiteCmsPagesTest); the public CMS reads of the API do the same.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('sends of a picture that was taken back neither its address nor what it showed', function (string $kind, string $address): void {
    $entry = CmsFixtures::entry($kind, 'about', 'en');
    [$gone, $stays] = [CmsFixtures::liveImage()->id, CmsFixtures::liveImage()->id];
    CmsFixtures::publish($entry, CmsFixtures::version($entry, ['blocks' => [
        CmsFixtures::imageBlock($gone, 'Rahima Begum at home', 'Rahima, 54'), CmsFixtures::paragraph(), CmsFixtures::imageBlock($stays, 'Our clinic'),
    ]]));
    $before = $this->getJson($address)->assertOk();
    expect($before->json('blocks.0'))->toMatchArray(['alt' => 'Rahima Begum at home', 'caption' => 'Rahima, 54']);

    DB::table('files')->where('id', $gone)->update(['deleted_at' => '2027-01-15 05:00:00+00']);
    // An app that holds the old answer is not told that it is still good.
    $after = $this->getJson($address, ['If-None-Match' => (string) $before->headers->get('ETag')])->assertOk();

    expect($after->json('blocks.0'))->toBe(['type' => 'image', 'url' => null, 'alt' => '', 'caption' => null])
        ->and($after->json('blocks.1'))->toBe(CmsFixtures::paragraph())
        ->and($after->json('blocks.2'))->toMatchArray(['type' => 'image', 'alt' => 'Our clinic', 'caption' => null])
        ->and($after->json('blocks.2.url'))->toEndWith("/media/{$stays}")
        ->and((string) $after->getContent())->not->toContain('Rahima')->not->toContain($gone);
})->with([['page', '/api/v1/cms/pages/about?locale=en'], ['post', '/api/v1/cms/posts/about?locale=en']]);

it('looks all pictures of a text up in one question, and asks nothing for a text without one', function (): void {
    $asked = function (int $pictures): int {
        $entry = CmsFixtures::entry('page', "with-{$pictures}", 'en');
        $blocks = [CmsFixtures::paragraph()];
        for ($number = 0; $number < $pictures; $number++) {
            $blocks[] = CmsFixtures::imageBlock(CmsFixtures::liveImage()->id);
        }
        CmsFixtures::publish($entry, CmsFixtures::version($entry, ['blocks' => $blocks]));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/cms/pages/with-{$pictures}?locale=en")->assertOk();
        $queries = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => preg_match('/\bfiles\b/', $sql) === 1);
        DB::disableQueryLog();

        return count($queries);
    };

    expect([$asked(0), $asked(1), $asked(4)])->toBe([0, 1, 1]);
});

it('says in the contract of the API that a picture may have no address', function (): void {
    $contract = (string) file_get_contents(base_path('openapi/openapi.yaml'));

    expect(preg_match("/type: \\{ type: string, enum: \\[image\\] \\}\\s+url: \\{ type: \\[string, 'null'\\]/", $contract))->toBe(1);
});
