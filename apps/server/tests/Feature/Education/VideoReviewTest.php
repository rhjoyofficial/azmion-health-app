<?php

declare(strict_types=1);

use App\Core\Directory\DoctorIdentityCheck;
use App\Models\User;
use App\Modules\Education\Actions\Review\AnswerReview;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\VideoNotices;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The approval of a doctor's video (plan-WP-23 decisions 14, 15, 31 and 34): every tick, a note to send back, what is approved is
 * what was seen, nobody decides about themselves, and an answer never stands without its row.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::login($this->doctor);
    $this->video = VideoFixtures::video($this->doctor, 'in_review');
    $this->lead = AccessFixtures::staff(['ML'], 'Sample Lead');
    AccessFixtures::signIn($this->lead, stepUp: false);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function reviewVideo(HealthVideo $video, array $over = []): TestResponse
{
    return VideoFixtures::send('POST', "/admin/videos/{$video->id}/review", VideoVisits::approval($video, $over));
}

it('approves with every tick, and keeps who saw which version', function (): void {
    $version = VideoFixtures::version($this->video);
    reviewVideo($this->video)->assertStatus(303);
    VideoVisits::commitChecks();

    $this->video->refresh();
    $row = HealthVideoReview::query()->sole();
    expect($this->video->status)->toBe('published')->and($this->video->reviewed_by)->toBe($this->lead->id)
        ->and($this->video->published_at)->toEqual($this->clock->now())->and($this->video->is_public)->toBeFalse()
        ->and($row->only(['row_version', 'source_file_id', 'reviewer_id', 'decision', 'note']))->toBe([
            'row_version' => $version, 'source_file_id' => $this->video->source_file_id, 'reviewer_id' => $this->lead->id, 'decision' => 'approved', 'note' => null])
        ->and(array_keys($row->checks))->toEqualCanonicalizing(ReviewChecks::KEYS)
        ->and($row->decided_at)->toEqual($this->video->reviewed_at)
        ->and(VideoVisits::audits($this->video->id))->toBe(['video.approved'])
        ->and(VideoFixtures::notices($this->login, VideoNotices::APPROVED))->toBe(1);
});

it('sends back with a note, which stands on the row and in the review and nowhere else', function (): void {
    Queue::fake([RemoveShownFilmsJob::class]);
    reviewVideo($this->video, ['decision' => 'sent_back', 'checks' => ['watched' => true], 'note' => ' Please name a source. '])->assertStatus(303);
    VideoVisits::commitChecks();

    $this->video->refresh();
    $audit = DB::table('audit_logs')->where('subject_id', $this->video->id)->get();
    expect($this->video->status)->toBe('rejected')->and($this->video->review_note)->toBe('Please name a source.')->and($this->video->person_shown_at)->toBeNull()
        ->and(HealthVideoReview::query()->sole()->note)->toBe('Please name a source.')
        ->and(HealthVideoReview::query()->sole()->checks['advice'])->toBeFalse()
        ->and($audit->pluck('action')->all())->toBe(['video.sent_back'])->and($audit[0]->reason)->toBeNull()
        ->and((string) json_encode($audit))->not->toContain('source.')
        ->and((string) json_encode(DB::table('notifications')->get()))->not->toContain('name a source')
        ->and(VideoFixtures::notices($this->login, VideoNotices::SENT_BACK))->toBe(1);
    Queue::assertNotPushed(RemoveShownFilmsJob::class);

    VideoFixtures::onConsole($this->doctor);
    $page = VideoVisits::open("/console/videos/{$this->video->id}", 'console/videos/edit');
    expect($page['sentBack']['note'])->toBe('Please name a source.')->and((string) json_encode($page))->not->toContain('Sample Lead');
});

it('closes the film at once when a person is shown who may not be shown', function (): void {
    Queue::fake([RemoveShownFilmsJob::class]);
    reviewVideo($this->video, ['decision' => 'sent_back', 'note' => 'The film shows somebody.', 'person_shown' => true])->assertStatus(303);

    $this->video->refresh();
    expect($this->video->isFilmGone())->toBeTrue()->and($this->login->can('watchOwn', $this->video))->toBeFalse()
        ->and(VideoVisits::audits($this->video->id))->toEqualCanonicalizing(['video.sent_back', 'video.person_shown']);
    Queue::assertPushed(RemoveShownFilmsJob::class, 1);
});

it('refuses an answer that is not whole', function (array $over, string $code): void {
    $answer = reviewVideo($this->video, $over)->assertStatus(422);
    expect($answer->json('code'))->toBe($code)
        ->and($this->video->refresh()->status)->toBe('in_review')->and(HealthVideoReview::query()->count())->toBe(0);
})->with([
    'a tick is missing' => [['checks' => ['watched' => true]], 'checks_missing'],
    'a tick that is only a word' => [['checks' => [...array_fill_keys(['watched', 'advice', 'cure', 'advertising', 'people'], true), 'language_topic' => 'yes']], 'checks_missing'],
    'no note' => [['decision' => 'sent_back'], 'note_missing'], 'an empty note' => [['decision' => 'sent_back', 'note' => '   '], 'note_missing'],
    'a note that is too long' => [['decision' => 'sent_back', 'note' => str_repeat('a', 501)], 'validation_failed'],
    'approved, though a person is shown' => [['person_shown' => true], 'validation_failed'],
    'no word about a person' => [['person_shown' => null], 'validation_failed'], 'no decision' => [['decision' => 'maybe'], 'validation_failed'],
]);

it('refuses an answer to a page that is old: taken back, changed and sent again meanwhile', function (): void {
    $old = VideoFixtures::version($this->video);
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('POST', "/console/videos/{$this->video->id}/take-back")->assertStatus(303);
    AccessFixtures::signIn($this->lead, stepUp: false);
    reviewVideo($this->video, ['version' => $old])->assertStatus(409)->assertJsonPath('code', 'stale_write');

    VideoFixtures::onConsole($this->doctor);
    $this->clock->advance('1 minute');
    $this->video->refresh();
    VideoFixtures::send('PATCH', "/console/videos/{$this->video->id}", [...$this->video->only(['description', 'topic_id', 'language', 'has_speech']), 'title' => 'Sample: something else',
        'version' => VideoFixtures::version($this->video)])->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$this->video->id}/submit", VideoVisits::promises($this->video->refresh()))->assertStatus(303);

    AccessFixtures::signIn($this->lead, stepUp: false);
    $this->withHeaders(['If-Match' => $old]);
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/review", VideoVisits::approval($this->video, ['version' => null]))->assertStatus(412);
    $this->flushHeaders();
    expect($this->video->refresh()->status)->toBe('in_review')->and(HealthVideoReview::query()->count())->toBe(0);
});

it('takes one answer: the second reviewer reads that it was decided', function (): void {
    $body = VideoVisits::approval($this->video);
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/review", $body, $key)->assertStatus(303);
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/review", $body, $key)->assertStatus(303);

    VideoFixtures::onAdmin('ADM');
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/review", [...$body, 'decision' => 'sent_back', 'note' => 'Another opinion'])
        ->assertStatus(409)->assertJsonPath('code', 'already_decided');
    expect(HealthVideoReview::query()->count())->toBe(1)->and($this->video->refresh()->status)->toBe('published');
});

it('lets nobody decide about an own video: the same phone number, the same BMDC number', function (string $by): void {
    if ($by === 'phone') {
        VideoVisits::commitChecks();
        DB::statement('ALTER TABLE users DISABLE TRIGGER USER');
        DB::table('users')->where('id', $this->lead->id)->update(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$this->login->id}')")]);
        DB::statement('ALTER TABLE users ENABLE TRIGGER USER');
    } else {
        $this->doctor = VideoFixtures::doctor(['bmdc_number' => 'A-54321']);
        $this->video = VideoFixtures::video($this->doctor, 'in_review');
        $this->lead = AccessFixtures::staff(['ML'], 'Sample Lead', bmdc: 'A-54321');
        AccessFixtures::signIn($this->lead, stepUp: false);
    }
    VideoFixtures::review($this->video, 'sent_back', AccessFixtures::staff(['ML'], 'Another Lead'));

    $open = VideoVisits::open("/admin/videos/review?video={$this->video->id}", 'admin/videos/review')['open'];
    expect($open['answer'])->toBeNull()->and($open['rounds'][0]['by'])->toBeNull()->and((string) json_encode($open))->not->toContain('Another Lead');
    reviewVideo($this->video)->assertStatus(403)->assertJsonPath('code', 'own_video');
    expect($this->video->refresh()->status)->toBe('in_review');
})->with(['phone', 'bmdc']);

it('leaves the video where it is when the row of the answer cannot be written, and the other way round', function (): void {
    $checks = array_fill_keys(ReviewChecks::KEYS, true);
    DB::statement("ALTER TABLE health_video_reviews ADD CONSTRAINT broken_for_a_test CHECK (decision <> 'approved')");
    expect(fn () => app(AnswerReview::class)->approve($this->lead, $this->video->id, $checks, null, VideoFixtures::version($this->video)))->toThrow(QueryException::class);
    DB::statement('ALTER TABLE health_video_reviews DROP CONSTRAINT broken_for_a_test');
    expect($this->video->refresh()->status)->toBe('in_review');

    // Without its row the move does not last: the database asks at the commit.
    expect(function (): void {
        DB::transaction(function (): void {
            $this->video->update(['status' => 'published', 'published_at' => now(), 'reviewed_by' => $this->lead->id, 'reviewed_at' => now()]);
            DB::statement('SET CONSTRAINTS health_videos_answer_has_row IMMEDIATE');
        });
    })->toThrow(QueryException::class);
    expect($this->video->refresh()->status)->toBe('in_review');
});

// ---------------------------------------------------------------- The page

it('shows the queue, the one that waits longest first, and the open video with all the decision needs', function (): void {
    $this->clock->advance('1 minute');
    $later = VideoFixtures::video(VideoFixtures::doctor(), 'in_review', ['public_allowed' => true]);
    VideoFixtures::promise($this->video);

    $props = VideoVisits::open("/admin/videos/review?video={$this->video->id}", 'admin/videos/review');
    expect(array_column($props['queue']['data'], 'title'))->toBe([$this->video->title, $later->title])
        ->and($props['open']['version'])->toBe(VideoFixtures::version($this->video))
        ->and($props['open']['doctor']['name'])->toBe($this->doctor->full_name)->and($props['open']['doctor']['bmdcNumber'])->toBe($this->doctor->bmdc_number)
        ->and($props['open']['doctor']['registeredUntil'])->toBe('2030-12-31')->and($props['open']['doctor']['isListed'])->toBeTrue()
        ->and(array_column($props['open']['checks'], 'key'))->toBe(ReviewChecks::KEYS)
        ->and($props['open']['website'])->toBe(['isAllowed' => false, 'lacksCaptions' => true])
        ->and($props['open']['isKnownFilm'])->toBeFalse()->and($props['open']['takenOffBefore'])->toBeNull()
        ->and($props['open']['answer'])->toEndWith("/admin/videos/{$this->video->id}/review")
        // No phone, no login and no id of the doctor.
        ->and((string) json_encode($props))->not->toContain($this->doctor->id)->not->toContain($this->login->id);
});

it('opens nothing for an id of nothing, a company video, a video that was not sent and one that is decided, all alike', function (): void {
    foreach ([(string) Str::uuid(), 'no-id', VideoFixtures::company('published')->id, VideoFixtures::video($this->doctor, 'ready')->id, VideoFixtures::video($this->doctor, 'rejected')->id] as $id) {
        expect(VideoVisits::open("/admin/videos/review?video={$id}", 'admin/videos/review')['open'])->toBeNull();
    }
    VideoFixtures::onAdmin('CE');
    VideoVisits::visit('/admin/videos/review')->assertForbidden();
});

it('tells the reviewer who took the video off before and why, and warns of no other video when there is none', function (): void {
    $staff = AccessFixtures::staff(['ADM'], 'Sample Admin');
    $video = VideoFixtures::video($this->doctor, 'published');
    VideoFixtures::promise($video);
    AccessFixtures::signIn($staff, stepUp: false);
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'The number was wrong.', 'person_shown' => false])->assertStatus(303);
    $this->clock->advance('1 minute');
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('PATCH', "/console/videos/{$video->id}", [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video)])->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", VideoVisits::promises($video))->assertStatus(303);

    AccessFixtures::signIn($this->lead, stepUp: false);
    $props = VideoVisits::open("/admin/videos/review?video={$video->id}", 'admin/videos/review');
    expect($props['open']['takenOffBefore']['by'])->toBe('Sample Admin')->and($props['open']['takenOffBefore']['reason'])->toBe('The number was wrong.')
        ->and($props['open']['isKnownFilm'])->toBeFalse()
        ->and(array_column($props['queue']['data'], 'isAgain', 'title')[$video->title])->toBeTrue()
        ->and(array_column($props['queue']['data'], 'isAgain', 'title')[$this->video->title])->toBeFalse();
});

it('says that patients do not see it while the doctor may not be booked, and takes the approval', function (): void {
    DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false]);
    expect(VideoVisits::open("/admin/videos/review?video={$this->video->id}", 'admin/videos/review')['open']['doctor']['isListed'])->toBeFalse();
    reviewVideo($this->video)->assertStatus(303);
    expect($this->video->refresh()->status)->toBe('published');
});

it('asks who somebody is once for the page', function (): void {
    foreach (range(1, 4) as $ignored) {
        VideoFixtures::review($this->video, 'sent_back');
    }
    $counter = new class implements DoctorIdentityCheck
    {
        public int $asked = 0;

        public function isSelf(User $user, string $doctorId): bool
        {
            $this->asked++;

            return false;
        }
    };
    app()->instance(DoctorIdentityCheck::class, $counter);
    VideoVisits::open("/admin/videos/review?video={$this->video->id}", 'admin/videos/review');
    expect($counter->asked)->toBe(1)->and(FactorsFixtures::user(['ML'], kind: 'staff')->account_kind)->toBe('staff');
});

it('keeps the note for the doctor until the video is sent again', function (): void {
    $note = 'Please name a source.';
    reviewVideo($this->video, ['decision' => 'sent_back', 'note' => $note])->assertStatus(303);
    $url = "/console/videos/{$this->video->id}";
    $shown = fn (): ?string => VideoVisits::open($url, 'console/videos/edit')['sentBack']['note'] ?? null;
    VideoFixtures::onConsole($this->doctor);
    expect($shown())->toBe($note);

    $this->clock->advance('1 minute');
    $this->video->refresh();
    VideoFixtures::send('PATCH', $url, [...$this->video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($this->video)])->assertStatus(303);
    expect($this->video->refresh()->status)->toBe('ready')->and($shown())->toBe($note);

    VideoFixtures::send('POST', "{$url}/submit", VideoVisits::promises($this->video))->assertStatus(303);
    expect($shown())->toBeNull();
    VideoFixtures::send('POST', "{$url}/take-back")->assertStatus(303);
    // It was put right and sent; the note was about the round before.
    expect($this->video->refresh()->status)->toBe('ready')->and($shown())->toBeNull();
});

it('keeps the note also while another film is on its way', function (): void {
    reviewVideo($this->video, ['decision' => 'sent_back', 'note' => 'Please name a source.'])->assertStatus(303);
    VideoFixtures::onConsole($this->doctor);
    $url = "/console/videos/{$this->video->id}";
    VideoFixtures::send('POST', "{$url}/another-film", ['version' => VideoFixtures::version($this->video->refresh())])->assertStatus(303);
    expect($this->video->refresh()->status)->toBe('draft')
        ->and(VideoVisits::open($url, 'console/videos/edit')['sentBack']['note'])->toBe('Please name a source.');
});

it('keeps the reason why staff took a video off until it is sent again, and says nothing of what the doctor took off alone', function (bool $byStaff): void {
    $video = VideoFixtures::video($this->doctor, 'published');
    $url = "/console/videos/{$video->id}";
    if ($byStaff) {
        VideoFixtures::send('POST', "/admin/videos/{$video->id}/unpublish", ['reason' => 'The number is wrong.', 'person_shown' => false])->assertStatus(303);
    }
    VideoFixtures::onConsole($this->doctor);
    if (! $byStaff) {
        VideoFixtures::send('POST', "{$url}/withdraw", ['reason' => 'My own reason'])->assertStatus(303);
    }
    $this->clock->advance('1 minute');
    $video->refresh();
    VideoFixtures::send('PATCH', $url, [...$video->only(['title', 'description', 'topic_id', 'language', 'has_speech']), 'version' => VideoFixtures::version($video)])->assertStatus(303);

    $page = VideoVisits::open($url, 'console/videos/edit');
    expect($page['state'])->toBe('ready')->and($page['takenOff']['reason'] ?? null)->toBe($byStaff ? 'The number is wrong.' : null);
    VideoFixtures::send('POST', "{$url}/submit", VideoVisits::promises($video->refresh()))->assertStatus(303);
    expect(VideoVisits::open($url, 'console/videos/edit')['takenOff'])->toBeNull();
})->with(['staff' => [true], 'the doctor' => [false]]);

it('does not warn of another video when it is this very one that was sent back or taken off', function (): void {
    $known = fn (HealthVideo $video): bool => VideoVisits::open("/admin/videos/review?video={$video->id}", 'admin/videos/review')['open']['isKnownFilm'];
    VideoFixtures::review($this->video, 'sent_back');
    expect($known($this->video))->toBeFalse();

    $twin = VideoFixtures::video($this->doctor, 'in_review', ['source_file_id' => $this->video->source_file_id]);
    expect($known($twin))->toBeTrue();
});
