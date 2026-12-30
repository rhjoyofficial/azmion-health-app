<?php

declare(strict_types=1);

use App\Core\Http\InvalidListQuery;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * Education\Actions\ReadPublicVideos (plan-WP-10 decision 24): the one rule for which health video anybody may see, and
 * nothing else decides. Every way in (the list, a video, its cover, its bytes, the sitemap) is asked here for each reason
 * a video may not show.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->videos = app(ReadPublicVideos::class);
});

/** @return list<string> the ids of a list, in its order */
function publicVideoIds(array $list): array
{
    return array_column($list['videos'], 'id');
}

/** What each way in answers for this video: all true for a public one, all false for any other. */
function publicVideoSeen(HealthVideo $video): array
{
    $reader = app(ReadPublicVideos::class);
    $language = $video->language;

    return [
        'any' => $reader->any($language),
        'list' => in_array($video->id, publicVideoIds($reader->list($language, null, null, null, 50)), true),
        'topics' => $reader->topics($language) !== [],
        'find' => $reader->find($video->id, $language) !== null,
        'more' => $reader->more((string) Str::uuid(), $language, 50) !== [],
        'standard plays' => $reader->playable(Videos::fileIdOf($video)),
        'low data plays' => $reader->playable(Videos::fileIdOf($video, 'low_data')),
        'cover' => $reader->isShown($video->id),
        'sitemap' => in_array($video->id, array_column($reader->sitemapEntries($language), 'id'), true),
    ];
}

it('shows a public company video that can be played, on every way in', function (): void {
    $video = Videos::public();
    Videos::cover($video);

    expect(array_unique(publicVideoSeen($video)))->toBe(['any' => true]);
});

it('hides a video for each reason alone, on every way in', function (Closure $hide): void {
    $video = Videos::public();
    Videos::cover($video);
    $hide($video);

    expect(array_filter(publicVideoSeen($video)))->toBe([]);
})->with([
    'private' => [Videos::makePrivate(...)],
    'taken off' => [Videos::takeOff(...)],
    'videos switched off' => [fn () => SiteFixtures::setting('videos.enabled', false)],
    'no known length' => [fn (HealthVideo $video) => DB::table('health_videos')->where('id', $video->id)->update(['duration_seconds' => null])],
    'the standard file deleted' => [fn (HealthVideo $video) => DB::table('files')->where('id', Videos::fileIdOf($video))->update(['deleted_at' => '2027-01-14 05:00:00+00'])],
    'the low data file deleted' => [fn (HealthVideo $video) => DB::table('files')->where('id', Videos::fileIdOf($video, 'low_data'))->update(['deleted_at' => '2027-01-14 05:00:00+00'])],
    'a file of another type' => [fn (HealthVideo $video) => DB::table('files')->where('id', Videos::fileIdOf($video))->update(['mime' => 'application/vnd.apple.mpegurl'])],
    'a file in another bucket' => [fn (HealthVideo $video) => DB::table('files')->where('id', Videos::fileIdOf($video, 'low_data'))->update(['bucket' => 'recordings'])],
]);

it('hides a video whose day of publishing is still to come, until that moment', function (): void {
    $video = Videos::public(['published_at' => '2027-01-15 07:00:00+00']);
    Videos::cover($video);

    expect(array_filter(publicVideoSeen($video)))->toBe([]);
    $this->clock->advance('59 minutes 59 seconds');
    expect(array_filter(publicVideoSeen($video)))->toBe([]);
    $this->clock->advance('1 second');
    expect(array_unique(publicVideoSeen($video)))->toBe(['any' => true]);
});

it('hides a video that is not published, whatever its status', function (string $status): void {
    $video = HealthVideo::factory()->company()->at($status)->create();
    foreach (['standard', 'low_data'] as $kind) {
        if (! $video->renditions()->where('kind', $kind)->exists()) {
            Videos::rendition($video, $kind, Videos::file());
        }
    }

    expect(array_filter(publicVideoSeen($video)))->toBe([]);
})->with(['draft', 'processing', 'failed', 'unpublished']);

it('hides the public video of a doctor who may not be booked (VideoDoctorRuleTest has the rest)', function (): void {
    $video = HealthVideo::factory()->create(['has_speech' => false, 'public_allowed' => true]);
    foreach (['standard', 'low_data'] as $kind) {
        Videos::rendition($video, $kind, Videos::file());
    }
    $reviewer = Videos::draft()->uploaded_by;
    $video->update(['status' => 'processing']);
    $video->update(['status' => 'ready']);
    $video->update(['status' => 'in_review', 'submitted_at' => '2027-01-10 05:00:00+00']);
    $video->update(['status' => 'published', 'published_at' => '2027-01-10 07:00:00+00', 'reviewed_by' => $reviewer, 'reviewed_at' => '2027-01-10 07:00:00+00']);
    $video->update(['is_public' => true]);

    DB::table('doctors')->where('id', $video->doctor_id)->update(['is_bookable' => false]);

    expect($video->refresh()->is_public)->toBeTrue()
        ->and(array_filter(publicVideoSeen($video)))->toBe([]);
});

it('hides a public video whose stream is not ready, should the guard of the table ever be gone', function (): void {
    $video = Videos::public();
    DB::statement('ALTER TABLE health_video_renditions DISABLE TRIGGER USER');
    HealthVideoRendition::query()->where('video_id', $video->id)->where('kind', 'low_data')->update(['status' => 'processing']);

    expect(array_filter(publicVideoSeen($video)))->toBe([]);
});

it('gives a video under its own language only', function (): void {
    $video = Videos::public(['language' => 'en']);

    expect($this->videos->find($video->id, 'en'))->not->toBeNull()
        ->and($this->videos->find($video->id, 'bn'))->toBeNull()
        ->and($this->videos->any('bn'))->toBeFalse()
        ->and($this->videos->topics('bn'))->toBe([])
        ->and($this->videos->sitemapEntries('bn'))->toBe([])
        ->and(publicVideoIds($this->videos->list('bn', null, null, null, 10)))->toBe([]);
});

it('gives exactly the fields a page shows', function (): void {
    $topic = Videos::topic('heart');
    $video = Videos::public([
        'topic_id' => $topic->id, 'title' => 'Sample: a title', 'description' => "One.\nTwo.", 'duration_seconds' => 245,
        // 20:30 UTC on the 9th is the 10th in Dhaka.
        'published_at' => '2027-01-09 20:30:00.123456+00',
    ]);
    Videos::cover($video, [960 => 60_000, 480 => 20_000]);

    $card = [
        'id' => $video->id, 'title' => 'Sample: a title', 'seconds' => 245, 'publishedOn' => '2027-01-10',
        'publisher' => ['name' => 'দরদী', 'bmdcNumber' => null], 'topic' => ['key' => 'heart', 'name' => 'বিষয় heart'],
        'cover' => [['width' => 480, 'bytes' => 20_000], ['width' => 960, 'bytes' => 60_000]],
    ];

    expect($this->videos->list('bn', null, null, null, 10))->toBe(['videos' => [$card], 'older' => null])
        ->and($this->videos->more((string) Str::uuid(), 'bn', 10))->toBe([$card])
        ->and($this->videos->find($video->id, 'bn'))->toBe([
            ...$card, 'description' => "One.\nTwo.", 'files' => [
                'standard' => ['id' => Videos::fileIdOf($video), 'bytes' => 56_000_000],
                'low_data' => ['id' => Videos::fileIdOf($video, 'low_data'), 'bytes' => 7_000_000],
            ],
            'captionsId' => null, 'doctorId' => null, 'language' => 'bn',
        ])
        ->and($this->videos->topics('bn'))->toBe([['key' => 'heart', 'name' => 'বিষয় heart']])
        ->and($this->videos->sitemapEntries('bn'))->toBe([['id' => $video->id, 'publishedOn' => '2027-01-10']]);
});

it('names the company in the language of the video, a topic in the language of the page, and no cover as an empty list', function (): void {
    $topic = Videos::topic('heart');
    Videos::public(['language' => 'en', 'topic_id' => $topic->id]);
    SiteFixtures::setting('brand.name_en', 'New Name');

    $card = $this->videos->list('en', null, null, null, 10)['videos'][0];

    expect($card['publisher'])->toBe(['name' => 'New Name', 'bmdcNumber' => null])
        ->and($card['topic'])->toBe(['key' => 'heart', 'name' => 'Topic heart'])
        ->and($card['cover'])->toBe([]);
});

it('gives no copy of a deleted cover', function (): void {
    $video = Videos::public();
    $cover = Videos::cover($video);
    DB::table('files')->where('object_key', "video-cover-variants/{$cover}/w480")->update(['deleted_at' => '2027-01-14 05:00:00+00']);

    expect($this->videos->find($video->id, 'bn')['cover'])->toBe([['width' => 960, 'bytes' => 60_000]]);
});

// ----- order, pages, topic, search -----

it('lists newest first, page after page, each video once, also at the same microsecond', function (): void {
    $topic = Videos::topic('heart')->id;
    $made = [];
    for ($number = 1; $number <= 7; $number++) {
        $at = $number <= 3 ? '2027-01-05 05:00:00.000001+00' : sprintf('2027-01-%02d 05:00:00+00', $number + 2);
        $made[] = ['at' => $at, 'id' => Videos::public(['topic_id' => $topic, 'published_at' => $at])->id];
    }
    usort($made, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

    $seen = [];
    $cursor = null;
    for ($page = 1; $page <= 3; $page++) {
        $list = $this->videos->list('bn', null, null, $cursor, 3);
        $seen[] = publicVideoIds($list);
        $cursor = $list['older'];
        // The cursor is the public id of the last video and nothing else (lead decision T1).
        expect($cursor)->toBe($page < 3 ? array_last(publicVideoIds($list)) : null);
    }

    expect(array_map(count(...), $seen))->toBe([3, 3, 1])
        ->and(array_merge(...$seen))->toBe(array_column($made, 'id'));
});

it('leads to no older page when the last video closes the page', function (): void {
    Videos::public();
    Videos::public();

    expect($this->videos->list('bn', null, null, null, 2)['older'])->toBeNull()
        ->and($this->videos->list('bn', null, null, null, 1)['older'])->not->toBeNull();
});

it('refuses a cursor that names no video of this very list', function (Closure $cursor): void {
    $heart = Videos::topic('heart')->id;
    $food = Videos::topic('food')->id;
    $kept = Videos::public(['topic_id' => $heart, 'title' => 'Sample: walking', 'published_at' => '2027-01-02 05:00:00+00']);
    $other = Videos::public(['topic_id' => $food, 'title' => 'Sample: eating', 'published_at' => '2027-01-08 05:00:00+00']);

    [$value, $topic, $q] = $cursor($other, $kept);

    expect(fn () => $this->videos->list('bn', $topic, $q, $value, 10))->toThrow(InvalidListQuery::class);
})->with([
    'unknown' => [fn (): array => [(string) Str::uuid(), null, null]],
    'no id' => [fn (): array => ["x' OR 1=1", null, null]],
    'made private since' => [function (HealthVideo $other): array {
        Videos::makePrivate($other);

        return [$other->id, null, null];
    }],
    'taken off since' => [function (HealthVideo $other): array {
        Videos::takeOff($other);

        return [$other->id, null, null];
    }],
    'the other language' => [fn (): array => [Videos::public(['language' => 'en'])->id, null, null]],
    'another topic' => [fn (HealthVideo $other): array => [$other->id, 'heart', null]],
    'another search' => [fn (HealthVideo $other): array => [$other->id, null, 'walking']],
    'nothing older is left' => [fn (HealthVideo $other, HealthVideo $kept): array => [$kept->id, null, null]],
]);

it('narrows the list to one topic and gives the topics that have a video in this language, in their order', function (): void {
    $food = Videos::topic('food', sort: 2);
    $heart = Videos::topic('heart', sort: 1);
    $off = Videos::topic('off', active: false);
    $empty = Videos::topic('empty');
    $hidden = Videos::topic('hidden');
    $english = Videos::topic('english');
    $video = Videos::public(['topic_id' => $heart->id]);
    Videos::public(['topic_id' => $food->id]);
    $without = Videos::public(['topic_id' => $off->id]);
    Videos::published(['topic_id' => $hidden->id]);
    Videos::public(['topic_id' => $english->id, 'language' => 'en']);

    expect(array_column($this->videos->topics('bn'), 'key'))->toBe(['heart', 'food'])
        ->and(publicVideoIds($this->videos->list('bn', 'heart', null, null, 10)))->toBe([$video->id])
        ->and(publicVideoIds($this->videos->list('bn', 'off', null, null, 10)))->toBe([])
        // A video of a switched-off topic stays, without the name of the topic.
        ->and($this->videos->find($without->id, 'bn')['topic'])->toBeNull()
        ->and(publicVideoIds($this->videos->list('bn', null, null, null, 10)))->toContain($without->id)
        ->and($empty->key)->toBe('empty');
});

it('searches the title for the very words', function (string $q, array $found): void {
    foreach (['Sample: 100% fruit', 'Sample: 1000 steps', 'Sample: a_b', 'Sample: aXb', 'Sample: back\\slash', 'নমুনা: হৃদয়ের যত্ন'] as $title) {
        Videos::public(['title' => $title]);
    }

    $titles = array_column($this->videos->list('bn', null, $q, null, 50)['videos'], 'title');

    expect($titles)->toEqualCanonicalizing($found);
})->with([
    'per cent is a sign, not a wildcard' => ['100%', ['Sample: 100% fruit']],
    'only a wildcard' => ['%%', []],
    'underscore too' => ['a_b', ['Sample: a_b']],
    'a backslash' => ['k\\s', ['Sample: back\\slash']],
    'any case' => ['FRUIT', ['Sample: 100% fruit']],
    // The letter "য়" can be typed as one sign or as two; both find it.
    'Bangla, as one sign' => ["হৃদ\u{09DF}", ['নমুনা: হৃদয়ের যত্ন']],
    'Bangla, as two signs' => ["হৃদ\u{09AF}\u{09BC}", ['নমুনা: হৃদয়ের যত্ন']],
    'a quote' => ["' OR '1'='1", []],
]);

it('gives more videos: the same topic first, then the newest, never the video itself', function (): void {
    $heart = Videos::topic('heart')->id;
    $food = Videos::topic('food')->id;
    $self = Videos::public(['topic_id' => $heart, 'published_at' => '2027-01-09 05:00:00+00']);
    $oldHeart = Videos::public(['topic_id' => $heart, 'published_at' => '2027-01-01 05:00:00+00']);
    $newHeart = Videos::public(['topic_id' => $heart, 'published_at' => '2027-01-02 05:00:00+00']);
    $newFood = Videos::public(['topic_id' => $food, 'published_at' => '2027-01-12 05:00:00+00']);
    $oldFood = Videos::public(['topic_id' => $food, 'published_at' => '2027-01-03 05:00:00+00']);
    Videos::published(['topic_id' => $heart]);
    Videos::public(['topic_id' => $heart, 'language' => 'en']);

    expect(array_column($this->videos->more($self->id, 'bn', 10), 'id'))->toBe([$newHeart->id, $oldHeart->id, $newFood->id, $oldFood->id])
        ->and(array_column($this->videos->more($self->id, 'bn', 3), 'id'))->toBe([$newHeart->id, $oldHeart->id, $newFood->id])
        ->and($this->videos->more($self->id, 'bn', 0))->toBe([]);
});

it('takes no word for an id', function (): void {
    Videos::public();

    expect($this->videos->find('no-id', 'bn'))->toBeNull()
        ->and($this->videos->playable('no-id'))->toBeFalse()
        ->and($this->videos->isShown('no-id'))->toBeFalse();
});

it('plays a rendition only: never the source file of a public video', function (): void {
    $video = Videos::public();

    expect($this->videos->playable($video->source_file_id))->toBeFalse();
});

it('gives a video a random id: its address does not tell when somebody uploaded it (lead decision T9)', function (): void {
    expect(Videos::draft()->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab]/');
});
