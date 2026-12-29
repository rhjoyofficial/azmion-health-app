<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Support\Str;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * "Create" pressed again after an answer that got lost: the page sends the same key, and there is one video. The kept answer is an
 * empty 303 without an address (Core), so the page goes to the list by itself: there the video has to stand.
 */

it('makes one video for one key, and the list shows it', function (string $surface, string $component): void {
    VideoFixtures::boot();
    $surface === 'console' ? VideoFixtures::onConsole(VideoFixtures::doctor()) : VideoFixtures::onAdmin('CE');
    $body = ['title' => 'How to sleep well', 'description' => null, 'topic_id' => HealthVideoTopic::factory()->create()->id, 'language' => 'bn', 'has_speech' => true];
    $key = [Idempotency::HEADER => (string) Str::uuid()];

    VideoFixtures::send('POST', "/{$surface}/videos", $body, $key)->assertStatus(303)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);
    VideoFixtures::send('POST', "/{$surface}/videos", $body, $key)->assertStatus(303)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');
    $video = HealthVideo::query()->sole();
    expect(json_encode(VideoVisits::open("/{$surface}/videos", $component), JSON_THROW_ON_ERROR))->toContain($video->id);

    // The same key with other words is no repetition.
    VideoFixtures::send('POST', "/{$surface}/videos", [...$body, 'title' => 'Another title'], $key)
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
    expect(HealthVideo::query()->count())->toBe(1);
})->with([['console', 'console/videos/index'], ['admin', 'admin/videos/index']]);
