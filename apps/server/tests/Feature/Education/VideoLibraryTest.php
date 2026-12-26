<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoTopic;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\SignUpFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The library of the staff (plan-WP-23 decisions 7, 14, 24, 31, 32, 35 and 36): what each member of staff reads of which video, the
 * company videos, taking off, publishing again and the history.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::login($this->doctor);
    $this->topic = HealthVideoTopic::factory()->create();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @param array<string, mixed> $over @return array<string, mixed> */
function libraryText(HealthVideo $video, array $over = []): array
{
    return [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video), ...$over];
}

/** @return array<string, mixed> */
function libraryPage(HealthVideo $video): array
{
    return VideoVisits::open("/admin/videos/{$video->id}", 'admin/videos/show');
}

// ---------------------------------------------------------------- The list

it('lists both kinds, the newest first, and shows of an unsent video only that it is there', function (): void {
    $unsent = VideoFixtures::video($this->doctor, 'ready', ['title' => 'MARKER secret title', 'cover_file_id' => VideoFixtures::file('image/jpeg'), 'duration_seconds' => 77]);
    $this->clock->advance('1 minute');
    $company = VideoFixtures::company('published');
    VideoFixtures::onAdmin('ML');

    $props = VideoVisits::open('/admin/videos', 'admin/videos/index');
    [$first, $second] = $props['videos']['data'];
    expect($first['publisher'])->toBe(['kind' => 'company'])->and($first['title'])->toBe($company->title)
        ->and($second['title'])->toBeNull()->and($second['topic'])->toBeNull()->and($second['language'])->toBeNull()->and($second['coverUrl'])->toBeNull()
        ->and($second['views'])->toBeNull()->and($second['seconds'])->toBe(77)
        ->and($second['publisher']['name'])->toBe($this->doctor->full_name)->and($second['publisher']['isListed'])->toBeTrue()
        ->and((string) json_encode($props))->not->toContain('MARKER')->not->toContain($this->doctor->id)
        ->and((string) json_encode($second))->not->toContain($unsent->topic_id);
});

it('does not find an unsent video by its topic, and says so of no other filter', function (): void {
    $unsent = VideoFixtures::video($this->doctor, 'ready', ['topic_id' => $this->topic->id]);
    $sent = VideoFixtures::video($this->doctor, 'in_review', ['topic_id' => $this->topic->id]);
    VideoFixtures::onAdmin('ML');
    $hrefs = fn (string $filter): array => array_map(fn (array $row): string => basename($row['href']), VideoVisits::open("/admin/videos?{$filter}", 'admin/videos/index')['videos']['data']);

    expect($hrefs("filter[topic]={$this->topic->id}"))->toBe([$sent->id])
        ->and($hrefs('filter[state]=ready'))->toBe([$unsent->id])
        ->and($hrefs('filter[publisher]=doctor'))->toEqualCanonicalizing([$unsent->id, $sent->id])
        ->and($hrefs('filter[publisher]=company'))->toBe([]);
    test()->getJson('/admin/videos?filter[title]=soap')->assertStatus(422);
    test()->getJson('/admin/videos?filter[topic]=soap')->assertStatus(422);
});

it('finds videos also by a topic that is switched off, and says that it is', function (): void {
    $video = VideoFixtures::company('published', ['topic_id' => $this->topic->id]);
    $this->topic->update(['is_active' => false]);
    VideoFixtures::onAdmin('CE');

    $page = VideoVisits::open('/admin/videos', 'admin/videos/index');
    expect(array_column($page['topics'], 'isActive', 'id')[$this->topic->id])->toBeFalse()
        // For a new video it cannot be chosen.
        ->and(array_column($page['create']['topics'], 'id'))->not->toContain($this->topic->id)
        ->and(VideoVisits::open("/admin/videos?filter[topic]={$this->topic->id}", 'admin/videos/index')['videos']['data'][0]['href'])->toEndWith($video->id);
});

it('asks nothing for each row', function (): void {
    foreach (range(1, 6) as $ignored) {
        VideoFixtures::video(VideoFixtures::doctor(), 'published', ['cover_file_id' => VideoFixtures::file('image/jpeg')]);
        VideoFixtures::run(VideoFixtures::company('processing'), 'waiting');
    }
    VideoFixtures::onAdmin('ML');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        VideoVisits::visit('/admin/videos')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count(); // the first visit fills the caches
    $many = $count();
    foreach (['doctor', 'company'] as $kind) {
        $keep = HealthVideo::query()->where('publisher_type', $kind)->value('id');
        VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('publisher_type', $kind)->where('id', '<>', $keep)->delete());
    }
    expect($count())->toBe($many);
});

it('gives each role the doors it has, and only those', function (): void {
    VideoFixtures::video($this->doctor, 'in_review');
    VideoFixtures::onAdmin('ML');
    $lead = VideoVisits::open('/admin/videos', 'admin/videos/index');
    expect($lead['review']['waiting'])->toBe(1)->and($lead['review']['oldestAt'])->not->toBeNull();

    VideoFixtures::onAdmin('CE');
    $editor = VideoVisits::open('/admin/videos', 'admin/videos/index');
    expect($editor['review'])->toBeNull()->and($editor['create'])->not->toBeNull();

    VideoFixtures::onAdmin('OPS');
    VideoVisits::visit('/admin/videos')->assertForbidden();
});

// ---------------------------------------------------------------- One video

it('opens an unsent video for nobody, also after it was sent and taken back', function (string $role): void {
    $video = VideoFixtures::video($this->doctor, 'in_review', ['title' => 'MARKER title', 'description' => 'MARKER words']);
    VideoFixtures::review($video, 'sent_back');
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/take-back")->assertStatus(303);

    VideoFixtures::onAdmin($role);
    $page = libraryPage($video);
    expect($page['text'])->toBeNull()->and($page['preview'])->toBeNull()->and($page['actions']['history'])->toBeNull()->and($page['actions']['review'])->toBeNull()
        ->and($page['submittedAt'])->toBeNull()->and($page['publishedAt'])->toBeNull()->and($page['views'])->toBeNull()
        ->and($page['film']['placeInQueue'])->toBeNull()->and($page['film']['uploaded'])->toBeNull()
        ->and((string) json_encode($page))->not->toContain('MARKER');
    VideoVisits::visit("/admin/videos/{$video->id}/history")->assertNotFound();
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/play")->assertNotFound();
})->with(['ML', 'ADM']);

it('names the topic of a video that is only read, as far as it is open', function (): void {
    VideoFixtures::onAdmin('ML');
    $topics = fn (HealthVideo $video): array => array_column(libraryPage($video)['topics'], 'id');
    [$sent, $unsent, $company] = [VideoFixtures::video($this->doctor, 'published'), VideoFixtures::video($this->doctor, 'ready'), VideoFixtures::company('published')];
    expect($topics($sent))->toBe([$sent->topic_id])->and($topics($unsent))->toBe([])->and($topics($company))->toBe([$company->topic_id]);
});

it('gives a content editor of a doctor video what patients see, and no way in', function (): void {
    $video = VideoFixtures::video($this->doctor, 'rejected');
    VideoFixtures::review($video, 'sent_back');
    VideoFixtures::onAdmin('CE');

    $page = libraryPage($video);
    expect($page['rounds'])->toBeNull()->and($page['preview'])->toBeNull()
        ->and(array_keys(array_filter($page['actions'])))->toBe(['back']);
    foreach (['unpublish' => ['reason' => 'A good reason', 'person_shown' => false], 'publish-again' => [], 'play' => [], 'another-film' => ['version' => 'x']] as $path => $body) {
        VideoFixtures::send('POST', "/admin/videos/{$video->id}/{$path}", $body)->assertNotFound();
    }
    VideoFixtures::send('PATCH', "/admin/videos/{$video->id}", libraryText($video))->assertNotFound();
    VideoFixtures::send('DELETE', "/admin/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertNotFound();
});

it('gives the reason of taking off only to who decides about doctors', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published');
    $lead = AccessFixtures::staff(['ML'], 'Sample Lead');
    AccessFixtures::signIn($lead, stepUp: false);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'MARKER why', 'person_shown' => false])->assertStatus(303);
    expect(libraryPage($video)['takenOff'])->toMatchArray(['by' => 'Sample Lead', 'reason' => 'MARKER why']);

    VideoFixtures::onAdmin('CE');
    expect(libraryPage($video)['takenOff']['reason'])->toBeNull();
});

it('offers "a person is shown" where it may be said now, and only once', function (): void {
    $press = fn (HealthVideo $video): string => PublicUrl::to("/admin/videos/{$video->id}/person-shown");
    VideoFixtures::onAdmin('ML');
    foreach (['rejected' => true, 'unpublished' => true, 'published' => false, 'in_review' => false, 'draft' => false, 'ready' => false] as $state => $may) {
        $video = VideoFixtures::video($this->doctor, $state);
        expect(libraryPage($video)['actions']['markPersonShown'])->toBe($may ? $press($video) : null, $state);
    }
    $company = VideoFixtures::company('unpublished');
    VideoFixtures::onAdmin('CE');
    expect(libraryPage($company)['actions']['markPersonShown'])->toBe($press($company))
        ->and(libraryPage(HealthVideo::query()->where('status', 'unpublished')->where('publisher_type', 'doctor')->firstOrFail())['actions']['markPersonShown'])->toBeNull();

    VideoFixtures::send('POST', $press($company), ['reason' => 'A patient is seen.', 'version' => VideoFixtures::version($company)])->assertStatus(303);
    $page = libraryPage($company);
    expect($page['actions']['markPersonShown'])->toBeNull()->and($page['actions']['publishAgain'])->toBeNull()->and($page['film']['state'])->toBe('gone')
        ->and($page['personShown']['reason'])->toBe('A patient is seen.');
});

it('offers it for a film the doctor took back, without a word of what is in the video, and the doctor reads why', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready', ['title' => 'MARKER title']);
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", VideoVisits::promises($video))->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/take-back")->assertStatus(303);

    VideoFixtures::onAdmin('ML');
    $page = libraryPage($video);
    expect($page['state'])->toBe('ready')->and($page['text'])->toBeNull()->and($page['preview'])->toBeNull()->and((string) json_encode($page))->not->toContain('MARKER');
    VideoFixtures::send('POST', $page['actions']['markPersonShown'], ['reason' => 'MARKER patient seen', 'version' => $page['version']])->assertStatus(303);
    $marked = libraryPage($video);
    expect($marked['state'])->toBe('rejected')->and($marked['personShown']['reason'])->toBe('MARKER patient seen')->and($marked['actions']['markPersonShown'])->toBeNull();

    VideoFixtures::onAdmin('CE');
    expect(libraryPage($video)['personShown'])->toMatchArray(['reason' => null])->and(libraryPage($video)['personShown']['at'])->not->toBeNull();

    VideoFixtures::onConsole($this->doctor);
    $own = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($own['state'])->toBe('rejected')->and($own['sentBack'])->toBeNull()->and($own['personShown']['reason'])->toBe('MARKER patient seen')
        ->and($own['film']['state'])->toBe('gone')->and($own['preview'])->toBeNull()->and($own['submit'])->toBeNull()
        ->and(array_keys(array_filter($own['actions'])))->toBe(['back']);
});

it('shows every round with its names to who decides, and opens the history', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published');
    $by = AccessFixtures::staff(['ADM'], 'Sample Admin');
    VideoFixtures::review($video, 'sent_back', $by);
    $this->clock->advance('1 minute');
    VideoFixtures::review($video, 'approved', $by);
    VideoFixtures::onAdmin('ML');

    $page = libraryPage($video);
    expect(array_column($page['rounds'], 'decision'))->toBe(['approved', 'sent_back'])->and($page['rounds'][0]['by'])->toBe('Sample Admin')
        ->and($page['actions']['history'])->toEndWith("/admin/videos/{$video->id}/history");
    VideoVisits::visit("/admin/videos/{$video->id}/history")->assertOk();
});

it('names nobody on an own video', function (): void {
    $doctor = VideoFixtures::doctor(['bmdc_number' => 'A-54321']);
    $video = VideoFixtures::video($doctor, 'published');
    $other = AccessFixtures::staff(['ADM'], 'Sample Admin');
    VideoFixtures::review($video, 'approved', $other);
    AccessFixtures::signIn($other, stepUp: false);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'The number was wrong.', 'person_shown' => false])->assertStatus(303);

    AccessFixtures::signIn(AccessFixtures::staff(['ML'], 'Own Lead', bmdc: 'A-54321'), stepUp: false);
    $page = libraryPage($video);
    expect($page['takenOff']['by'])->toBeNull()->and($page['rounds'][0]['by'])->toBeNull()->and($page['actions']['history'])->toBeNull()
        ->and((string) json_encode($page))->not->toContain('Sample Admin');
    VideoVisits::visit("/admin/videos/{$video->id}/history")->assertNotFound();
});

it('says why a film failed as staff read it, and what hangs since when', function (): void {
    $video = VideoFixtures::company('processing');
    VideoFixtures::run($video, 'cutting', ['started_at' => $this->clock->now(), 'tries' => 2]);
    VideoFixtures::onAdmin('ML');
    expect(libraryPage($video)['film']['state'])->toBe('preparing')->and(libraryPage($video)['stuck'])->toBeNull();

    $this->clock->advance('3 hours');
    VideoFixtures::onAdmin('ML');
    $page = libraryPage($video);
    expect($page['film']['isSlow'])->toBeTrue()->and($page['stuck']['attempt'])->toBe(2)->and($page['stuck']['minutes'])->toBeGreaterThanOrEqual(180);

    $failed = VideoFixtures::company('failed');
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $failed->id)->update(['fail_code' => 'memory_up']));
    $page = libraryPage($failed);
    expect($page['failedBecauseForStaff'])->not->toBeNull()->and($page['actions']['tryAgain'])->not->toBeNull()->and($page['film']['state'])->toBe('failed');
});

it('says of a film that failed on our side that staff have to start it, and that nobody has to send it again', function (): void {
    [$ours, $theirs] = [VideoFixtures::video($this->doctor, 'failed'), VideoFixtures::video($this->doctor, 'failed')];
    foreach ([[$ours, 'cutter_lost'], [$theirs, 'too_long']] as [$video, $code]) {
        VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['fail_code' => $code]));
    }
    VideoFixtures::onAdmin('ML');
    $rows = array_column(VideoVisits::open('/admin/videos', 'admin/videos/index')['videos']['data'], 'waitsForStaff', 'href');
    expect($rows)->toBe([PublicUrl::to("/admin/videos/{$theirs->id}") => false, PublicUrl::to("/admin/videos/{$ours->id}") => true])
        ->and(libraryPage($ours)['failedBecauseForStaff'])->toContain('Try again')
        ->and(libraryPage($ours)['actions']['tryAgain'])->not->toBeNull();

    VideoFixtures::onConsole($this->doctor);
    $own = VideoVisits::open("/console/videos/{$ours->id}", 'console/videos/edit')['film'];
    expect($own['waitsForStaff'])->toBeTrue()->and($own['failedBecause'])->toContain('our side')->toContain('need not send it again')->not->toContain('Try again')
        ->and(VideoVisits::open("/console/videos/{$theirs->id}", 'console/videos/edit')['film']['waitsForStaff'])->toBeFalse();
});

it('names the longest time a film may take when one was too long', function (): void {
    $video = VideoFixtures::video($this->doctor, 'failed');
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['fail_code' => 'too_long']));
    SignUpFixtures::setting('videos.max_minutes', 9);
    VideoFixtures::onAdmin('ML');
    expect(libraryPage($video)['failedBecauseForStaff'])->toContain('9 minutes');
    VideoFixtures::onConsole($this->doctor);
    expect(VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['film']['failedBecause'])->toContain('9 minutes');
});

// ---------------------------------------------------------------- Company videos

it('makes, changes and deletes a company video, with the promises on its page', function (): void {
    $editor = VideoFixtures::onAdmin('CE');
    VideoFixtures::send('POST', '/admin/videos', ['title' => 'Sample: vaccines', 'description' => null, 'topic_id' => $this->topic->id, 'language' => 'en', 'has_speech' => false])->assertStatus(303);
    $video = HealthVideo::query()->sole();
    expect($video->only(['publisher_type', 'doctor_id', 'uploaded_by', 'status']))->toBe(['publisher_type' => 'company', 'doctor_id' => null, 'uploaded_by' => $editor->id, 'status' => 'draft']);

    $page = libraryPage($video);
    expect($page['actions']['promises']['wordingVersion'])->toBe(VideoPromises::VERSION)->and($page['actions']['upload'])->not->toBeNull()
        ->and($page['rounds'])->toBeNull()->and($page['film']['state'])->toBe('none');

    VideoFixtures::send('PATCH', "/admin/videos/{$video->id}", libraryText($video, ['title' => 'Sample: other']))->assertStatus(303);
    VideoFixtures::send('PATCH', "/admin/videos/{$video->id}", libraryText($video, ['title' => 'Sample: old page', 'version' => $page['version']]))->assertStatus(409)->assertJsonPath('code', 'stale_write');
    VideoFixtures::send('DELETE', "/admin/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect(HealthVideo::query()->count())->toBe(0)->and(VideoVisits::audits($video->id))->toBe(['video.created', 'video.text_changed', 'video.deleted']);
});

it('has the same limit of unsent videos for staff', function (): void {
    $editor = VideoFixtures::onAdmin('CE');
    foreach (['draft', 'processing', 'failed'] as $state) {
        VideoFixtures::company($state, ['uploaded_by' => $editor->id]);
    }
    VideoFixtures::send('POST', '/admin/videos', ['title' => 'Sample: vaccines', 'description' => null, 'topic_id' => $this->topic->id, 'language' => 'en', 'has_speech' => false])
        ->assertStatus(409)->assertJsonPath('code', 'too_many_unfinished');
});

it('says before the form that no company video more can be begun, with words that fit', function (): void {
    $editor = VideoFixtures::onAdmin('CE');
    $list = fn (): array => VideoVisits::open('/admin/videos', 'admin/videos/index');
    foreach (['draft', 'processing'] as $state) {
        VideoFixtures::company($state, ['uploaded_by' => $editor->id]);
    }
    expect($list()['create'])->not->toBeNull()->and($list()['unfinished'])->toBe(['now' => 2, 'max' => 3]);

    $failed = VideoFixtures::company('failed', ['uploaded_by' => $editor->id]);
    expect($list()['create'])->toBeNull()->and($list()['unfinished'])->toBe(['now' => 3, 'max' => 3]);

    // An old page still has the form. A company video is never "sent".
    $words = VideoFixtures::send('POST', '/admin/videos', ['title' => 'Sample: vaccines', 'description' => null, 'topic_id' => $this->topic->id, 'language' => 'en', 'has_speech' => false])
        ->assertStatus(409)->json('detail');
    expect($words)->toContain('company videos')->not->toContain('Send');
    // The same words where another film takes the last place, and where the film would begin.
    $off = VideoFixtures::company('unpublished', ['uploaded_by' => $editor->id]);
    expect(VideoFixtures::send('POST', "/admin/videos/{$off->id}/another-film", ['version' => VideoFixtures::version($off)])->assertStatus(409)->json('detail'))->toBe($words);

    VideoFixtures::send('DELETE', "/admin/videos/{$failed->id}", ['version' => VideoFixtures::version($failed)])->assertStatus(303);
    expect($list()['create'])->not->toBeNull();
    VideoFixtures::onAdmin('ML');
    expect($list()['create'])->toBeNull()->and($list()['unfinished'])->toBeNull();
});

it('takes the public switch away when speech is added to a live video without subtitles', function (): void {
    $video = VideoFixtures::company('published', ['has_speech' => false]);
    DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);
    VideoFixtures::onAdmin('CE');
    VideoFixtures::send('PATCH', "/admin/videos/{$video->id}", libraryText($video, ['has_speech' => true]))->assertStatus(303);

    expect($video->refresh()->is_public)->toBeFalse()->and($video->status)->toBe('published')->and($video->has_speech)->toBeTrue();
});

it('deletes no company video that was published, and none with work under way', function (): void {
    VideoFixtures::onAdmin('CE');
    foreach (['published', 'unpublished'] as $state) {
        $video = VideoFixtures::company($state);
        VideoFixtures::send('DELETE', "/admin/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_was_published');
    }
    $video = VideoFixtures::company('processing');
    VideoFixtures::run($video, 'waiting');
    expect(libraryPage($video)['actions']['remove'])->toBeNull();
    VideoFixtures::send('DELETE', "/admin/videos/{$video->id}", ['version' => VideoFixtures::version($video)])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
});

it('gives another film to a company video that is off or failed, not to one that is live', function (string $state, int $status): void {
    $video = VideoFixtures::company($state);
    VideoFixtures::onAdmin('CE');
    expect(libraryPage($video)['actions']['anotherFilm'] !== null)->toBe($status === 303);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus($status);
    expect($video->refresh()->status)->toBe($status === 303 ? 'draft' : $state);
})->with([['unpublished', 303], ['failed', 303], ['published', 409]]);

// ---------------------------------------------------------------- Taking off and publishing again

it('takes a doctor video off: the doctor gets a notice without a reason, the audit has none', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published', ['public_allowed' => true]);
    $lead = VideoFixtures::onAdmin('ML');
    foreach ([['person_shown' => false], ['reason' => 'abc', 'person_shown' => false], ['reason' => 'A good reason'], ['reason' => 'A good reason', 'person_shown' => 'maybe']] as $body) {
        VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", $body)->assertStatus(422);
    }
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'MARKER why', 'person_shown' => false])->assertStatus(303);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'Pressed again', 'person_shown' => false])->assertStatus(303);

    $audit = DB::table('audit_logs')->where('subject_id', $video->id)->get();
    expect($video->refresh()->only(['status', 'unpublished_by', 'unpublish_reason', 'person_shown_at']))->toBe(['status' => 'unpublished', 'unpublished_by' => $lead->id, 'unpublish_reason' => 'MARKER why', 'person_shown_at' => null])
        ->and($audit->pluck('action')->all())->toBe(['video.unpublished'])->and($audit[0]->reason)->toBeNull()
        ->and((string) json_encode($audit))->not->toContain('MARKER')
        ->and((string) json_encode(DB::table('notifications')->get()))->not->toContain('MARKER')
        ->and(VideoFixtures::notices($this->login, VideoNotices::TAKEN_OFF))->toBe(1);

    VideoFixtures::onConsole($this->doctor);
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['takenOff'])->toMatchArray(['by' => 'staff', 'reason' => 'MARKER why'])->and((string) json_encode($page))->not->toContain($lead->id);
});

it('does not lose the tick when the doctor was faster with taking off', function (): void {
    Queue::fake();
    $video = VideoFixtures::video($this->doctor, 'published');
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/withdraw", ['reason' => 'My own reason'])->assertStatus(303);

    VideoFixtures::onAdmin('ML');
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'Somebody is shown', 'person_shown' => false])->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'Somebody is shown', 'person_shown' => true])->assertStatus(303);
    expect($video->refresh()->isFilmGone())->toBeTrue()->and($video->unpublish_reason)->toBe('My own reason')->and($video->person_shown_reason)->toBe('Somebody is shown');
});

it('publishes a company video again, and no other', function (): void {
    $video = VideoFixtures::company('unpublished');
    $this->clock->advance('1 day');
    $doctors = VideoFixtures::video($this->doctor, 'unpublished');
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$video->id}/publish-again")->assertStatus(303);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/publish-again")->assertStatus(303);
    $video->refresh();
    expect($video->status)->toBe('published')->and($video->unpublish_reason)->toBeNull()->and($video->unpublished_at)->toBeNull()->and($video->published_at)->toEqual($this->clock->now())
        ->and(VideoVisits::audits($video->id))->toBe(['video.published']);

    expect(libraryPage($doctors)['actions']['publishAgain'])->toBeNull();
    VideoFixtures::send('POST', "/admin/videos/{$doctors->id}/publish-again")->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
});
