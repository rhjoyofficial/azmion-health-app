<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * "Send" and "take back" (plan-WP-23 decisions 12, 16, 18 and 34): the three promises for this film, a person looks at it, or it is
 * published at once while approval is switched off, but never a video or a film that staff took off or sent back.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->lead = AccessFixtures::staff(['ML']);
    $this->login = VideoFixtures::onConsole($this->doctor);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function submitVideo(HealthVideo $video, array $over = []): int
{
    return VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", [...VideoVisits::promises($video), ...$over])->getStatusCode();
}

function submitWithoutApproval(): void
{
    SiteFixtures::setting('videos.doctor_needs_approval', false);
    expect(app(SettingsService::class)->bool('videos.doctor_needs_approval'))->toBeFalse();
}

it('sends a ready video to the reviewers, with the promise for this film', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['submit']['needsApproval'])->toBeTrue()->and($page['submit']['wordingVersion'])->toBe(VideoPromises::VERSION)
        ->and(array_column($page['submit']['promises'], 'key'))->toBe(VideoPromises::KEYS)
        ->and($page['submit']['promises'][1]['text'])->toContain('No patient');

    expect(submitVideo($video))->toBe(303);

    $video->refresh();
    $promise = HealthVideoStatement::query()->sole();
    expect($video->status)->toBe('in_review')->and($video->submitted_at)->toEqual($this->clock->now())->and($video->public_allowed)->toBeFalse()
        ->and($video->published_at)->toBeNull()
        ->and($promise->only(['video_id', 'user_id', 'source_file_id', 'wording_version']))->toBe([
            'video_id' => $video->id, 'user_id' => $this->login->id, 'source_file_id' => $video->source_file_id, 'wording_version' => VideoPromises::VERSION])
        ->and(VideoVisits::audits($video->id))->toBe(['video.submitted'])
        ->and(VideoFixtures::notices($this->lead, VideoNotices::WAITING))->toBe(1);
});

it('leaves the answer about the website alone, also when an old page still sends one', function (bool $answer, mixed $sent, bool $needsApproval): void {
    SiteFixtures::setting('videos.doctor_needs_approval', $needsApproval);
    $video = VideoFixtures::video($this->doctor, 'ready', ['public_allowed' => ! $answer, 'has_speech' => false]);
    $body = [...VideoVisits::promises($video), ...$sent];
    VideoFixtures::send('PUT', "/console/videos/{$video->id}/public-allowed", ['allowed' => $answer])->assertStatus(204);

    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", $body)->assertStatus(303);
    expect($video->refresh()->public_allowed)->toBe($answer)->and($video->status)->toBe($needsApproval ? 'in_review' : 'published')
        ->and(array_values(array_filter(VideoVisits::audits($video->id), fn (string $action): bool => str_starts_with($action, 'video.website'))))
        ->toBe([$answer ? 'video.website_allowed' : 'video.website_refused']);
})->with(['a no' => false, 'a yes' => true])
    ->with(['nothing' => [[]], 'the old yes' => [['public_allowed' => true]], 'the old no' => [['public_allowed' => false]], 'nonsense' => [['public_allowed' => ['x']]]])
    ->with(['with approval' => true, 'without approval' => false]);

it('refuses without every promise, with older words, and from an old page', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $given = array_fill_keys(VideoPromises::KEYS, true);
    $send = fn (array $over) => VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", [...VideoVisits::promises($video), ...$over]);

    $send(['promises' => [...$given, 'people' => false]])->assertStatus(422)->assertJsonPath('code', 'promises_missing')->assertJsonPath('missing', ['people']);
    $send(['promises' => []])->assertStatus(422);
    $send(['promises' => null])->assertStatus(422);
    $send(['wording_version' => '2026-12-1'])->assertStatus(409)->assertJsonPath('code', 'wording_changed');
    $send(['version' => null])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect($video->refresh()->status)->toBe('ready')->and(HealthVideoStatement::query()->count())->toBe(0);
});

it('sends only a ready video', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", VideoVisits::promises($video))->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect(VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['submit'])->toBeNull();
})->with(['draft', 'processing', 'failed', 'in_review', 'rejected', 'published', 'unpublished']);

it('sends once when the button is pressed twice, and once from two tabs', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    $body = VideoVisits::promises($video);
    $key = ['Idempotency-Key' => (string) Str::uuid()];

    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", $body, $key)->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", $body, $key)->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", $body)->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect(VideoFixtures::notices($this->lead, VideoNotices::WAITING))->toBe(1)->and(VideoVisits::audits($video->id))->toBe(['video.submitted']);
});

it('takes a video back, and sends the same film again with the promise it has', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    submitVideo($video);
    $this->clock->advance('1 minute');
    $back = "/console/videos/{$video->id}/take-back";
    VideoFixtures::send('POST', $back)->assertStatus(303);
    VideoFixtures::send('POST', $back)->assertStatus(303);
    expect($video->refresh()->status)->toBe('ready');

    $this->clock->advance('1 minute');
    expect(submitVideo($video->refresh()))->toBe(303)
        ->and($video->refresh()->status)->toBe('in_review')
        ->and(HealthVideoStatement::query()->count())->toBe(1)
        ->and(VideoVisits::audits($video->id))->toBe(['video.submitted', 'video.taken_back', 'video.submitted']);
});

it('takes nothing back that does not wait', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/take-back")->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect($video->refresh()->status)->toBe($state);
})->with(['draft', 'rejected', 'published', 'unpublished']);

// ---------------------------------------------------------------- Approval switched off (decision 18)

it('publishes at once while approval is switched off, and says no word to the reviewers', function (): void {
    submitWithoutApproval();
    $video = VideoFixtures::video($this->doctor, 'ready');
    expect(VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['submit']['needsApproval'])->toBeFalse()
        ->and(submitVideo($video))->toBe(303);

    $video->refresh();
    expect($video->status)->toBe('published')->and($video->published_at)->toEqual($this->clock->now())->and($video->reviewed_at)->toBeNull()
        ->and($video->is_public)->toBeFalse()
        ->and(HealthVideoStatement::query()->count())->toBe(1)
        ->and(VideoVisits::audits($video->id))->toEqualCanonicalizing(['video.submitted', 'video.published'])
        ->and(VideoFixtures::notices($this->lead, VideoNotices::WAITING))->toBe(0);
});

it('lets a person look again at a video that staff took off or sent back, and gives the doctor no reason', function (string $state): void {
    submitWithoutApproval();
    $video = VideoFixtures::video($this->doctor, $state);
    $this->clock->advance('1 minute');
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video)])->assertStatus(303);
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['submit']['needsApproval'])->toBeFalse();

    $answer = VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", VideoVisits::promises($video->refresh()));
    $answer->assertStatus(303)->assertSessionMissing('errors');
    expect($video->refresh()->status)->toBe('in_review');
})->with(['rejected', 'unpublished']);

it('publishes again at once what the doctor alone took off', function (): void {
    submitWithoutApproval();
    $video = VideoFixtures::video($this->doctor, 'published');
    VideoFixtures::send('POST', "/console/videos/{$video->id}/withdraw", ['reason' => 'A better title'])->assertStatus(303);
    $this->clock->advance('1 minute');
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video)])->assertStatus(303);
    expect(submitVideo($video->refresh()))->toBe(303);

    $video->refresh();
    expect($video->status)->toBe('published')->and($video->unpublished_at)->toBeNull()->and($video->unpublished_by)->toBeNull()->and($video->unpublish_reason)->toBeNull();
});

it('lets a person look at a film that staff refused under another title, also of another doctor', function (string $state): void {
    submitWithoutApproval();
    $refused = VideoFixtures::video(VideoFixtures::doctor(), $state);
    VideoFixtures::promise($refused);
    $video = VideoFixtures::video($this->doctor, 'ready');
    $other = VideoFixtures::video($this->doctor, 'ready');
    DB::statement('UPDATE files SET sha256 = (SELECT sha256 FROM files WHERE id = ?) WHERE id = ?', [$refused->source_file_id, $video->source_file_id]);

    expect(submitVideo($video))->toBe(303)->and($video->refresh()->status)->toBe('in_review')
        ->and(submitVideo($other))->toBe(303)->and($other->refresh()->status)->toBe('published');
})->with(['rejected', 'unpublished']);

it('knows a film again that staff took off, also when its video has another film now', function (): void {
    submitWithoutApproval();
    $first = VideoFixtures::video($this->doctor, 'unpublished');
    VideoFixtures::promise($first);
    $sha = DB::table('files')->where('id', $first->source_file_id)->selectRaw("encode(sha256, 'hex') AS sha")->value('sha');
    $this->clock->advance('1 minute');
    VideoFixtures::send('POST', "/console/videos/{$first->id}/another-film", ['version' => VideoFixtures::version($first)])->assertStatus(303);

    $video = VideoFixtures::video($this->doctor, 'ready');
    DB::statement("UPDATE files SET sha256 = decode(?, 'hex') WHERE id = ?", [$sha, $video->source_file_id]);
    expect(submitVideo($video))->toBe(303)->and($video->refresh()->status)->toBe('in_review');
});
