<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoTopic;
use App\Modules\Education\Support\VideoFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The own videos of a doctor (plan-WP-23 decisions 3, 4, 12, 13, 17, 24 and 26): the list, a new one, its text, another film, the
 * yes to the website, taking off and deleting. Sending is SubmitVideoTest, cover and subtitles are VideoSmallFilesTest.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::onConsole($this->doctor);
    $this->topic = HealthVideoTopic::factory()->create();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @param array<string, mixed> $over @return array<string, mixed> */
function myVideoText(HealthVideoTopic $topic, array $over = []): array
{
    return [...['title' => 'Sample: washing hands', 'description' => 'With soap.', 'topic_id' => $topic->id, 'language' => 'bn', 'has_speech' => true], ...$over];
}

/** The body of a save of this video, with its own text. @param array<string, mixed> $over @return array<string, mixed> */
function myVideoSame(HealthVideo $video, array $over = []): array
{
    return [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video), ...$over];
}

function myVideoSuspend(string $doctorId): void
{
    DB::table('doctors')->where('id', $doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);
}

// ---------------------------------------------------------------- The list

it('lists the own videos only, the one changed last first, 20 on a page, and asks nothing for each row', function (): void {
    VideoFixtures::video(VideoFixtures::doctor(), 'published');
    foreach (range(1, 21) as $number) {
        $this->clock->advance('1 minute');
        VideoFixtures::video($this->doctor, 'unpublished', ['title' => "Sample: number {$number}", 'topic_id' => $this->topic->id]);
    }

    $props = VideoVisits::open('/console/videos', 'console/videos/index');
    expect($props['videos']['data'])->toHaveCount(20)
        ->and($props['videos']['data'][0]['title'])->toBe('Sample: number 21')
        ->and($props['videos']['meta']['has_more'])->toBeTrue();
    $next = VideoVisits::open('/console/videos?cursor='.$props['videos']['meta']['next_cursor'], 'console/videos/index');
    expect(array_column($next['videos']['data'], 'title'))->toBe(['Sample: number 1']);

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        VideoVisits::visit('/console/videos')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $many = $count();
    HealthVideo::query()->where('doctor_id', $this->doctor->id)->where('title', '<>', 'Sample: number 3')->delete();
    expect($count())->toBe($many);
});

it('filters by state, and refuses a filter it does not know', function (): void {
    VideoFixtures::video($this->doctor, 'ready');
    VideoFixtures::video($this->doctor, 'published');

    $props = VideoVisits::open('/console/videos?filter[state]=published', 'console/videos/index');
    expect(array_column($props['videos']['data'], 'state'))->toBe(['published'])->and($props['filters'])->toBe(['state' => 'published']);
    test()->getJson('/console/videos?filter[state]=nothing')->assertStatus(422);
    test()->getJson('/console/videos?filter[doctor]=x')->assertStatus(422);
});

it('shows views only of a video that was published', function (): void {
    VideoFixtures::video($this->doctor, 'ready');
    $published = VideoFixtures::video($this->doctor, 'published');
    DB::table('health_videos')->where('id', $published->id)->update(['play_count' => 12]);

    $rows = array_column(VideoVisits::open('/console/videos', 'console/videos/index')['videos']['data'], null, 'state');
    expect($rows['ready']['views'])->toBeNull()->and($rows['published']['views'])->toBe(12)->and($rows['published']['coverUrl'])->toBeNull();
});

it('offers no new video when too many are not sent yet, and none while suspended', function (): void {
    $open = VideoVisits::open('/console/videos', 'console/videos/index');
    expect($open['create'])->not->toBeNull()->and($open['unfinished'])->toBe(['now' => 0, 'max' => 3])
        ->and(array_column($open['create']['topics'], 'id'))->toBe([$this->topic->id]);

    foreach (['draft', 'failed', 'ready'] as $state) {
        VideoFixtures::video($this->doctor, $state);
    }
    $full = VideoVisits::open('/console/videos', 'console/videos/index');
    expect($full['create'])->toBeNull()->and($full['unfinished'])->toBe(['now' => 3, 'max' => 3]);

    HealthVideo::query()->where('status', '<>', 'ready')->delete();
    myVideoSuspend($this->doctor->id);
    $suspended = VideoVisits::open('/console/videos', 'console/videos/index');
    expect($suspended['isSuspended'])->toBeTrue()->and($suspended['create'])->toBeNull();
});

// ---------------------------------------------------------------- A new one

it('makes a draft of the doctor who is signed in, with an audit row that holds no title', function (): void {
    $answer = VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic, [
        'title' => '  Sample: washing hands ', 'doctor_id' => VideoFixtures::doctor()->id, 'status' => 'published']));

    $video = HealthVideo::query()->sole();
    $answer->assertStatus(303);
    expect((string) $answer->headers->get('Location'))->toEndWith("/console/videos/{$video->id}")
        ->and($video->only(['doctor_id', 'uploaded_by', 'publisher_type', 'status', 'title', 'description', 'source_file_id', 'is_public', 'public_allowed']))->toBe([
            'doctor_id' => $this->doctor->id, 'uploaded_by' => $this->login->id, 'publisher_type' => 'doctor', 'status' => 'draft',
            'title' => 'Sample: washing hands', 'description' => 'With soap.', 'source_file_id' => null, 'is_public' => false, 'public_allowed' => false,
        ])
        ->and($video->is_sample)->toBe($this->login->is_sample)
        ->and(VideoVisits::audits($video->id))->toBe(['video.created'])
        ->and((string) json_encode(DB::table('audit_logs')->where('subject_id', $video->id)->get()))->not->toContain('washing');
});

it('makes one video of a double press', function (): void {
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic), $key)->assertStatus(303);
    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic), $key)->assertStatus(303);

    expect(HealthVideo::query()->count())->toBe(1);
});

it('refuses what is no text of a video, and keeps nothing of it in the session', function (array $over, string $field): void {
    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic, $over))->assertStatus(422)->assertJsonStructure(['errors' => [$field]]);
    VideoVisits::form('POST', '/console/videos', myVideoText($this->topic, $over))->assertStatus(303)->assertSessionHasErrors($field);

    expect(HealthVideo::query()->count())->toBe(0)
        ->and((string) json_encode(session()->all()))->not->toContain('With soap');
})->with([
    'too short' => [['title' => ' ab '], 'title'], 'too long' => [['title' => str_repeat('a', 121)], 'title'],
    'a sign nobody sees' => [['title' => "Sample\u{0}title"], 'title'], 'two lines' => [['title' => "Sample\ntitle"], 'title'],
    'a long description' => [['description' => str_repeat('a', 2001)], 'description'], 'a hidden sign' => [['description' => "a\u{0}b"], 'description'],
    'another language' => [['language' => 'hi'], 'language'], 'no answer about speech' => [['has_speech' => null], 'has_speech'],
    'no topic' => [['topic_id' => 'x'], 'topic_id'],
]);

it('refuses a topic that is switched off or unknown', function (): void {
    $off = HealthVideoTopic::factory()->create(['is_active' => false]);
    foreach ([$off->id, (string) Str::uuid()] as $id) {
        VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic, ['topic_id' => $id]))->assertStatus(422)->assertJsonPath('code', 'topic_off');
    }
    expect(HealthVideo::query()->count())->toBe(0);
});

it('makes no fourth video while three are not sent', function (): void {
    foreach (['draft', 'failed', 'ready'] as $state) {
        VideoFixtures::video($this->doctor, $state);
    }
    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic))->assertStatus(409)->assertJsonPath('code', 'too_many_unfinished');
    HealthVideo::query()->where('status', 'draft')->sole()->delete();
    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic))->assertStatus(303);
});

it('makes and changes nothing for a suspended doctor, with words', function (): void {
    myVideoSuspend($this->doctor->id);
    $video = VideoFixtures::video($this->doctor, 'ready');

    VideoFixtures::send('POST', '/console/videos', myVideoText($this->topic))->assertStatus(403)->assertJsonPath('code', 'doctor_suspended');
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", myVideoSame($video))->assertStatus(403)->assertJsonPath('code', 'doctor_suspended');
    // The same answer for no video at all.
    VideoFixtures::send('PATCH', '/console/videos/'.Str::uuid(), myVideoSame($video))->assertStatus(403);
});

// ---------------------------------------------------------------- The text

it('saves the text of a video on its way and leaves its state', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", myVideoSame($video, ['title' => 'Sample: other words', 'has_speech' => false]))->assertStatus(303);

    $video->refresh();
    expect($video->title)->toBe('Sample: other words')->and($video->has_speech)->toBeFalse()->and($video->status)->toBe($state)
        ->and(VideoVisits::audits($video->id))->toBe(['video.text_changed']);
})->with(['draft', 'processing', 'failed', 'ready']);

it('opens a video again that was sent back or taken off, also with the same words', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $before = $video->only(['unpublished_at', 'unpublished_by']);
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", myVideoSame($video))->assertStatus(303);

    $video->refresh();
    expect($video->status)->toBe('ready')->and($video->reviewed_at)->toBeNull()->and($video->reviewed_by)->toBeNull()
        // Who took it off stays on the row until the next publication: a person has to look again.
        ->and($video->only(['unpublished_at', 'unpublished_by']))->toEqual($before);
})->with(['rejected', 'unpublished']);

it('keeps a topic that was switched off meanwhile, and takes no other such topic', function (): void {
    $video = VideoFixtures::video($this->doctor);
    $video->topic->update(['is_active' => false]);
    $off = HealthVideoTopic::factory()->create(['is_active' => false]);

    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", myVideoSame($video, ['title' => 'Sample: other words']))->assertStatus(303);
    $video->refresh();
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", myVideoSame($video, ['topic_id' => $off->id]))->assertStatus(422)->assertJsonPath('code', 'topic_off');
    $choices = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['topics'];
    expect(array_column($choices, 'id'))->toEqualCanonicalizing([$this->topic->id, $video->topic_id]);
});

it('refuses a save from an old page', function (): void {
    $video = VideoFixtures::video($this->doctor);
    $body = myVideoSame($video, ['title' => 'Sample: first tab']);
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", $body)->assertStatus(303);

    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", [...$body, 'title' => 'Sample: second tab'])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", [...$body, 'version' => null])->assertStatus(409);
    expect($video->refresh()->title)->toBe('Sample: first tab');
});

// ---------------------------------------------------------------- Another film

it('throws the film away and starts again, from each state where that is allowed', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state, ['cover_file_id' => VideoFixtures::file('image/jpeg'), 'caption_file_id' => VideoFixtures::file('text/vtt')]);
    expect(app(VideoFiles::class)->ofFilm($video))->toHaveCount($state === 'failed' ? 3 : 5);
    VideoFixtures::upload($video, status: 'complete');
    $before = $video->only(['title', 'topic_id', 'language', 'public_allowed']);

    VideoFixtures::send('POST', "/console/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    $video->refresh();
    expect($video->status)->toBe('draft')
        ->and(array_filter($video->only(['source_file_id', 'duration_seconds', 'cover_file_id', 'caption_file_id', 'fail_code', 'reviewed_at', 'reviewed_by', 'source_removed_at'])))->toBe([])
        ->and($video->only(array_keys($before)))->toBe($before)
        ->and($video->renditions()->count())->toBe(0)
        ->and($video->uploads()->sole()->status)->toBe('ended')
        ->and(VideoVisits::audits($video->id))->toBe(['video.film_removed']);
})->with(['ready', 'rejected', 'unpublished', 'failed']);

it('lets the doctor stop a wrong film that is still on its way, and keeps the rest of the draft', function (): void {
    $video = VideoFixtures::withoutFilm($this->doctor, ['cover_file_id' => VideoFixtures::file('image/jpeg')]);
    $url = "/console/videos/{$video->id}";
    VideoFixtures::send('POST', "{$url}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect(VideoVisits::open($url, 'console/videos/edit')['actions']['anotherFilm'])->toBeNull();

    $upload = VideoFixtures::upload($video);
    VideoFixtures::pieces($upload, 1);
    expect(VideoVisits::open($url, 'console/videos/edit')['actions']['anotherFilm'])->not->toBeNull();
    VideoFixtures::send('POST', "{$url}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect($upload->refresh()->status)->toBe('ended')->and($video->refresh()->status)->toBe('draft')->and($video->cover_file_id)->not->toBeNull();
});

it('does not throw the film of a sent video away when no place is left to begin again', function (): void {
    $video = VideoFixtures::video($this->doctor, 'rejected');
    foreach (range(1, 3) as $ignored) {
        VideoFixtures::video($this->doctor);
    }
    VideoFixtures::send('POST', "/console/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])
        ->assertStatus(409)->assertJsonPath('code', 'too_many_unfinished');
    expect($video->refresh()->source_file_id)->not->toBeNull();
});

it('refuses another film while the present one is being prepared', function (): void {
    $video = VideoFixtures::video($this->doctor, 'processing');
    VideoFixtures::run($video, 'cutting');
    VideoFixtures::send('POST', "/console/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect($video->refresh()->source_file_id)->not->toBeNull();
});

// ---------------------------------------------------------------- The website

it('takes the yes and the no in every state, and neither makes an open page old', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $version = VideoFixtures::version($video);
    $url = "/console/videos/{$video->id}/public-allowed";

    foreach ([true, true, false, false] as $answer) {
        $this->clock->advance('1 second');
        VideoFixtures::send('PUT', $url, ['allowed' => $answer])->assertStatus(204);
        expect($video->refresh()->public_allowed)->toBe($answer);
    }
    expect(VideoVisits::audits($video->id))->toBe(['video.website_allowed', 'video.website_refused'])
        ->and(VideoFixtures::version($video))->toBe($version);
    VideoFixtures::send('PUT', $url, [])->assertStatus(422);
})->with(['draft', 'in_review', 'published', 'rejected']);

it('tells what counts now, for a switch whose answer got lost', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state, ['public_allowed' => true]);
    $url = "/console/videos/{$video->id}/public-allowed";

    $answer = VideoFixtures::send('GET', $url)->assertOk()->assertExactJson(['allowed' => true]);
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    // Also while the work is paused: a suspended doctor may say no, and may read what became of it.
    myVideoSuspend($this->doctor->id);
    VideoFixtures::send('PUT', $url, ['allowed' => false])->assertStatus(204);
    VideoFixtures::send('GET', $url)->assertOk()->assertExactJson(['allowed' => false]);

    VideoFixtures::onConsole(VideoFixtures::doctor());
    VideoFixtures::send('GET', $url)->assertNotFound();
})->with(['draft', 'published']);

it('ends the public switch with a no, in the same statement', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published', ['public_allowed' => true, 'has_speech' => false]);
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)
        ->update(['reviewed_at' => now(), 'reviewed_by' => VideoFixtures::onAdmin('ML')->id, 'is_public' => true]));
    VideoFixtures::onConsole($this->doctor);
    expect(VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['website'])->toBe(['isAllowed' => true, 'isPublicNow' => true, 'needsCaptions' => false]);

    VideoFixtures::send('PUT', "/console/videos/{$video->id}/public-allowed", ['allowed' => false])->assertStatus(204);
    expect($video->refresh()->public_allowed)->toBeFalse()->and($video->is_public)->toBeFalse()->and($video->status)->toBe('published');
});

it('lets a suspended doctor take the yes, a video and a published one back, and nothing else', function (): void {
    $published = VideoFixtures::video($this->doctor, 'published', ['public_allowed' => true]);
    $waiting = VideoFixtures::video($this->doctor, 'in_review');
    myVideoSuspend($this->doctor->id);

    $page = VideoVisits::open("/console/videos/{$published->id}", 'console/videos/edit');
    expect(array_keys(array_filter($page['actions'])))->toEqualCanonicalizing(['website', 'withdraw', 'back'])->and($page['isHiddenWithDoctor'])->toBeTrue();
    VideoFixtures::send('PUT', "/console/videos/{$published->id}/public-allowed", ['allowed' => false])->assertStatus(204);
    VideoFixtures::send('PUT', "/console/videos/{$published->id}/public-allowed", ['allowed' => true])->assertStatus(403)->assertJsonPath('code', 'doctor_suspended');
    VideoFixtures::send('POST', "/console/videos/{$published->id}/withdraw", ['reason' => 'No longer right'])->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$waiting->id}/take-back")->assertStatus(303);
    VideoFixtures::send('DELETE', "/console/videos/{$waiting->id}", ['version' => VideoFixtures::version($waiting)])->assertStatus(403);
});

// ---------------------------------------------------------------- Taking off

it('takes a published video off, with the reason on the row and not in the audit', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published');
    // A field the form does not have changes nothing.
    VideoFixtures::send('POST', "/console/videos/{$video->id}/withdraw", ['reason' => ' The advice is old. ', 'person_shown' => true])->assertStatus(303);

    $video->refresh();
    $audit = DB::table('audit_logs')->where('subject_id', $video->id)->get();
    expect($video->status)->toBe('unpublished')->and($video->unpublished_by)->toBe($this->login->id)->and($video->unpublish_reason)->toBe('The advice is old.')
        ->and($video->person_shown_at)->toBeNull()->and($video->is_public)->toBeFalse()
        ->and($audit->pluck('action')->all())->toBe(['video.withdrawn'])->and($audit[0]->reason)->toBeNull()
        ->and((string) json_encode($audit))->not->toContain('advice');
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['takenOff']['by'])->toBe('me')->and($page['takenOff']['reason'])->toBe('The advice is old.');

    // The second press of the same button changes nothing and says nothing wrong.
    VideoFixtures::send('POST', "/console/videos/{$video->id}/withdraw", ['reason' => 'Once more'])->assertStatus(303);
    expect($video->refresh()->unpublish_reason)->toBe('The advice is old.')->and(VideoVisits::audits($video->id))->toBe(['video.withdrawn']);
});

it('refuses to take off what is not published, or without a good reason', function (): void {
    $published = VideoFixtures::video($this->doctor, 'published');
    foreach ([[], ['reason' => ' abc '], ['reason' => str_repeat('a', 501)], ['reason' => "a hidden\u{0}sign"]] as $body) {
        VideoFixtures::send('POST', "/console/videos/{$published->id}/withdraw", $body)->assertStatus(422);
    }
    foreach (['ready', 'in_review', 'rejected'] as $state) {
        $video = VideoFixtures::video($this->doctor, $state);
        VideoFixtures::send('POST', "/console/videos/{$video->id}/withdraw", ['reason' => 'No longer right'])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    }
    expect($published->refresh()->status)->toBe('published');
});

// ---------------------------------------------------------------- Deleting

it('deletes a video that was never sent, with every file that belongs to it', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $pieces = VideoFixtures::pieces(VideoFixtures::upload($video, status: $state === 'draft' ? 'open' : 'used'), 1, 2);
    $files = [...app(VideoFiles::class)->ofFilm($video), ...$pieces];

    // The files go after the commit of the deletion: with it rolled back nothing is lost.
    DB::beginTransaction();
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect(HealthVideo::query()->find($video->id))->toBeNull()->and(VideoVisits::audits($video->id))->toBe(['video.deleted'])
        ->and(StoredFile::query()->whereIn('id', $files)->whereNotNull('deleted_at')->count())->toBe(0);
    DB::rollBack();
    expect(HealthVideo::query()->find($video->id))->not->toBeNull();

    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect(HealthVideo::query()->find($video->id))->toBeNull()
        ->and(StoredFile::query()->whereIn('id', $files)->whereNotNull('deleted_at')->count())->toBe(count($files));
})->with(['draft', 'failed', 'ready']);

it('never deletes a video that was sent, also after it was taken back', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state === 'taken back' ? 'in_review' : $state);
    if ($state === 'taken back') {
        VideoFixtures::send('POST', "/console/videos/{$video->id}/take-back")->assertStatus(303);
    }
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_was_sent');
    expect(VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['actions']['remove'])->toBeNull();
})->with(['taken back', 'in_review', 'rejected', 'published', 'unpublished']);

it('does not delete a video whose film is being cut, and does while it only waits', function (): void {
    $video = VideoFixtures::video($this->doctor, 'processing');
    $run = VideoFixtures::run($video, 'cutting');
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');

    $run->update(['status' => 'waiting']);
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect(DB::table('health_video_runs')->count())->toBe(0);
});
