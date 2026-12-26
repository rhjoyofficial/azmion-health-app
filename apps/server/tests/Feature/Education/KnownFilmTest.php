<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\KnownFilm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilmFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * A film that staff took off is known for good (plan-WP-23 decision 18): the fact stands at the film, not at the video it came with,
 * so it stays when that video gets another film and a person approves that one.
 *
 * A film with the mark "a person is shown" is closed: nobody publishes it again, under any title. One that was only sent back or
 * taken off may be published by the company, and the staff read what happened. Both at the same moment: Wp23ClosedFilmRaceTest.
 */

const KNOWN_FILM = 'the film with the wrong advice';

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    Queue::fake();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(function (): void {
    FilmFixtures::removeObjects();
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** Every step a minute later: a new round of the approval needs a new time. */
function knownFilmStep(string $url, array $body): void
{
    test()->clock->advance('1 minute');
    VideoFixtures::send('POST', $url, $body)->assertStatus(303);
}

function knownFilmSent(HealthVideo $video, string $film): string
{
    FilmFixtures::wholeWay(FilmFixtures::whole($video, $film));
    VideoFixtures::onConsole(test()->doctor);
    knownFilmStep("/console/videos/{$video->id}/submit", VideoVisits::promises($video->refresh()));

    return $video->refresh()->status;
}

function knownFilmApproved(HealthVideo $video): void
{
    VideoFixtures::onAdmin('ML');
    knownFilmStep("/admin/videos/{$video->id}/review", VideoVisits::approval($video));
    expect($video->refresh()->status)->toBe('published');
}

it('lets a person look at a film that staff took off, also after its video was approved with another film', function (): void {
    $first = VideoFixtures::withoutFilm($this->doctor);
    knownFilmSent($first, KNOWN_FILM);
    knownFilmApproved($first);
    knownFilmStep("/admin/videos/{$first->id}/unpublish", ['reason' => 'Dangerous advice', 'person_shown' => false]);

    VideoFixtures::onConsole($this->doctor);
    knownFilmStep("/console/videos/{$first->id}/another-film", ['version' => VideoFixtures::version($first->refresh())]);
    expect(knownFilmSent($first->refresh(), 'another film, without harm'))->toBe('in_review');
    knownFilmApproved($first);
    expect($first->unpublished_at)->toBeNull();

    SiteFixtures::setting('videos.doctor_needs_approval', false);
    expect(knownFilmSent(VideoFixtures::withoutFilm($this->doctor), KNOWN_FILM))->toBe('in_review')
        ->and(knownFilmSent(VideoFixtures::withoutFilm($this->doctor), 'a film nobody has seen'))->toBe('published');
});

/** The video shows another film now, and nothing at the video tells of the one before. */
function knownFilmForgotten(HealthVideo $video): void
{
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update([
        'status' => 'published', 'source_file_id' => VideoFixtures::file(), 'unpublished_at' => null, 'unpublished_by' => null, 'unpublish_reason' => null,
    ]));
}

it('knows a film of the company that staff took off, and not one its doctor took off alone', function (string $who): void {
    $video = $who === 'staff' ? VideoFixtures::company('published') : VideoFixtures::video($this->doctor, 'published');
    VideoFixtures::promise($video);
    $again = VideoFixtures::video($this->doctor, 'ready', ['source_file_id' => $video->source_file_id]);
    $who === 'staff' ? VideoFixtures::onAdmin('ML') : VideoFixtures::onConsole($this->doctor);
    knownFilmStep($who === 'staff' ? "/admin/videos/{$video->id}/unpublish" : "/console/videos/{$video->id}/withdraw", ['reason' => 'Old advice', 'person_shown' => false]);
    knownFilmForgotten($video);

    expect(KnownFilm::is($again))->toBe($who === 'staff');
})->with(['staff', 'the doctor']);

// ---- "a person is shown": the film is closed under every title

/** A film of the doctor that staff approved, took off and said no to for good. */
function knownFilmMarked(): HealthVideo
{
    $video = VideoFixtures::withoutFilm(test()->doctor);
    knownFilmSent($video, KNOWN_FILM);
    knownFilmApproved($video);
    knownFilmStep("/admin/videos/{$video->id}/unpublish", ['reason' => 'MARKER a patient is seen', 'person_shown' => true]);

    return $video->refresh();
}

/** A video of the company whose film goes the whole way. */
function knownFilmOfCompany(string $film = KNOWN_FILM): HealthVideo
{
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null]);
    FilmFixtures::wholeWay(FilmFixtures::whole($video, $film));

    return $video->refresh();
}

/** @return array<string, mixed> the page of the staff */
function knownFilmPage(HealthVideo $video): array
{
    return VideoVisits::open("/admin/videos/{$video->id}", 'admin/videos/show');
}

/** @return array<string, mixed>|null what the last row "published" says */
function knownFilmPublishing(HealthVideo $video): ?array
{
    $after = DB::table('audit_logs')->where('subject_id', $video->id)->where('action', 'video.published')->orderByDesc('occurred_at')->value('after');

    return $after === null ? null : json_decode($after, true, flags: JSON_THROW_ON_ERROR);
}

it('never publishes a closed film again: its run ends as failed, and nothing of it can be played', function (string $who): void {
    $marked = knownFilmMarked();
    FilmFixtures::run(new RemoveShownFilmsJob);

    $video = $who === 'the company'
        ? VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null])
        : VideoFixtures::withoutFilm(VideoFixtures::doctor());
    $run = FilmFixtures::whole($video, KNOWN_FILM);
    FilmFixtures::wholeWay($run);

    $video->refresh();
    expect([$video->status, $video->fail_code, $video->published_at, $video->cover_file_id])->toBe(['failed', 'film_closed', null, null])
        ->and([$run->refresh()->status, $run->fail_code])->toBe(['failed', 'film_closed'])
        ->and($video->renditions()->count())->toBe(0)
        ->and(FilmFixtures::filesOf($video))->toBe(['source' => 1])
        ->and($video->statements()->count())->toBe(0)
        ->and(VideoVisits::audits($video->id))->toContain('video.film_failed')->not->toContain('video.film_ready')->not->toContain('video.published');

    VideoFixtures::onAdmin('ML');
    $page = knownFilmPage($video);
    expect($page['failedBecauseForStaff'])->toContain('shows a person who may not be shown')->toContain('not published')->toContain('another film')
        ->and($page['actions']['tryAgain'])->toBeNull();
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/run/try-again")->assertStatus(409)->assertJsonPath('code', 'nothing_to_try');
    if ($who === 'the company') {
        expect($page['sameFilm'])->toBe([['what' => 'person_shown', 'title' => $marked->title, 'href' => $page['sameFilm'][0]['href']]])
            ->and($page['sameFilm'][0]['href'])->toEndWith("/admin/videos/{$marked->id}");
    }

    // The next film of somebody else goes through.
    expect(knownFilmOfCompany('a film nobody has seen')->status)->toBe('published');
})->with(['the company', 'another doctor']);

it('does not tell a doctor why the film is not taken: it can be the film of somebody else', function (): void {
    knownFilmMarked();
    $other = VideoFixtures::doctor();
    $video = VideoFixtures::withoutFilm($other);
    FilmFixtures::wholeWay(FilmFixtures::whole($video, KNOWN_FILM));

    VideoFixtures::onConsole($other);
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['film']['failedBecause'])->toBe('This film cannot be shown here. Please send another film.')
        ->and($page['actions']['anotherFilm'])->not->toBeNull()
        ->and((string) json_encode($page))->not->toContain('MARKER')->not->toContain('film_closed')->not->toContain('may not be shown');
});

it('lets the company publish a film that was only sent back or taken off, and tells the staff what happened, and where', function (string $what): void {
    $before = VideoFixtures::withoutFilm($this->doctor);
    knownFilmSent($before, KNOWN_FILM);
    if ($what === 'taken_off') {
        knownFilmApproved($before);
        knownFilmStep("/admin/videos/{$before->id}/unpublish", ['reason' => 'MARKER old advice', 'person_shown' => false]);
    } else {
        VideoFixtures::onAdmin('ML');
        knownFilmStep("/admin/videos/{$before->id}/review", VideoVisits::approval($before, ['decision' => 'sent_back', 'note' => 'MARKER no source']));
    }

    $video = knownFilmOfCompany();
    expect($video->status)->toBe('published')
        ->and(knownFilmPublishing($video))->toEqual(['known_film' => $what, 'known_film_video_id' => $before->id, 'status' => 'published']);

    VideoFixtures::onAdmin('CE');
    $page = knownFilmPage($video);
    expect($page['sameFilm'])->toHaveCount(1)
        ->and($page['sameFilm'][0])->toMatchArray(['what' => $what, 'title' => $before->title])
        ->and($page['sameFilm'][0]['href'])->toEndWith("/admin/videos/{$before->id}")
        // The reason is for whoever decides, on the other page.
        ->and((string) json_encode($page))->not->toContain('MARKER');

    // The doctor has it back: what it is called is the doctor's own again.
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $before->id)->update(['status' => 'ready', 'title' => 'MARKER title']));
    expect(knownFilmPage($video)['sameFilm'][0]['title'])->toBeNull();
})->with(['taken_off', 'sent_back']);

it('says nothing about a film nobody stopped, nor about what staff did with the very same video', function (): void {
    $video = knownFilmOfCompany('a film nobody has seen');
    expect(knownFilmPublishing($video))->toEqual(['status' => 'published']);
    VideoFixtures::onAdmin('ML');
    knownFilmStep("/admin/videos/{$video->id}/unpublish", ['reason' => 'One moment', 'person_shown' => false]);
    knownFilmStep("/admin/videos/{$video->id}/publish-again", []);

    expect($video->refresh()->status)->toBe('published')
        ->and(knownFilmPublishing($video))->toEqual(['status' => 'published'])
        ->and(knownFilmPage($video)['sameFilm'])->toBe([]);
});

it('does not publish a closed film again by the button, whether the mark stands at this video or at another one', function (): void {
    $own = knownFilmOfCompany('the first film of the company');
    $same = knownFilmOfCompany();
    VideoFixtures::onAdmin('ML');
    knownFilmStep("/admin/videos/{$own->id}/unpublish", ['reason' => 'A patient is seen', 'person_shown' => true]);
    knownFilmStep("/admin/videos/{$same->id}/unpublish", ['reason' => 'One moment', 'person_shown' => false]);
    expect(knownFilmPage($same)['actions']['publishAgain'])->not->toBeNull();
    knownFilmMarked();

    VideoFixtures::onAdmin('ML');
    foreach ([[$own, 'film_gone'], [$same, 'film_closed']] as [$video, $code]) {
        VideoFixtures::send('POST', "/admin/videos/{$video->id}/publish-again")->assertStatus(409)->assertJsonPath('code', $code);
        expect($video->refresh()->status)->toBe('unpublished')
            ->and(knownFilmPage($video)['actions']['publishAgain'])->toBeNull();
    }
});

it('tells the reviewer of a film that was closed meanwhile why, and takes no approval for it', function (): void {
    $waiting = VideoFixtures::withoutFilm(VideoFixtures::doctor());
    FilmFixtures::wholeWay(FilmFixtures::whole($waiting, KNOWN_FILM));
    $late = VideoFixtures::withoutFilm(VideoFixtures::doctor());
    FilmFixtures::wholeWay(FilmFixtures::whole($late, KNOWN_FILM));
    $send = function (HealthVideo $video): void {
        VideoFixtures::onConsole(Doctor::query()->findOrFail($video->doctor_id));
        knownFilmStep("/console/videos/{$video->id}/submit", VideoVisits::promises($video->refresh()));
    };
    $send($waiting);
    VideoFixtures::onAdmin('ML');
    expect(VideoVisits::open("/admin/videos/review?video={$waiting->id}", 'admin/videos/review')['open']['isClosedFilm'])->toBeFalse();
    knownFilmMarked();

    // Also while approval is switched off a person gets it, and the doctor reads no more than always.
    SiteFixtures::setting('videos.doctor_needs_approval', false);
    $send($late);
    expect($late->refresh()->status)->toBe('in_review');

    foreach ([$waiting, $late] as $video) {
        VideoFixtures::onAdmin('ML');
        $open = VideoVisits::open("/admin/videos/review?video={$video->id}", 'admin/videos/review')['open'];
        expect($open['isClosedFilm'])->toBeTrue()->and($open['isKnownFilm'])->toBeTrue();
        VideoFixtures::send('POST', "/admin/videos/{$video->id}/review", VideoVisits::approval($video->refresh()))->assertStatus(409)->assertJsonPath('code', 'film_closed');
        expect($video->refresh()->status)->toBe('in_review');
        knownFilmStep("/admin/videos/{$video->id}/review", VideoVisits::approval($video, ['decision' => 'sent_back', 'note' => 'Please send another film', 'person_shown' => true]));
        expect($video->refresh()->status)->toBe('rejected')->and($video->person_shown_at)->not->toBeNull();
    }
});

it('lists after the mark the other videos with the same film that can still be seen, and takes none of them off', function (): void {
    $live = knownFilmOfCompany();
    $other = knownFilmOfCompany('a film nobody has seen');
    $marked = knownFilmMarked();

    $shown = knownFilmPage($marked)['personShown'];
    expect($shown['stillLive'])->toBe([['title' => $live->title, 'href' => $shown['stillLive'][0]['href']]])
        ->and($shown['stillLive'][0]['href'])->toEndWith("/admin/videos/{$live->id}")
        ->and([$live->refresh()->status, $other->refresh()->status])->toBe(['published', 'published']);

    knownFilmStep("/admin/videos/{$live->id}/unpublish", ['reason' => 'A patient is seen', 'person_shown' => true]);
    expect(knownFilmPage($marked)['personShown']['stillLive'])->toBe([]);
});

/** A doctor's video that waits for approval, with this film. */
function knownFilmWaiting(string $film = KNOWN_FILM): HealthVideo
{
    $video = VideoFixtures::withoutFilm(test()->doctor);
    expect(knownFilmSent($video, $film))->toBe('in_review');
    VideoFixtures::onAdmin('ML');

    return $video;
}

it('names the live twins of a film before the decision, and leads to them after the mark', function (bool $hasTwin): void {
    $live = knownFilmOfCompany($hasTwin ? KNOWN_FILM : 'a film nobody has seen');
    $video = knownFilmWaiting();
    $open = VideoVisits::open("/admin/videos/review?video={$video->id}", 'admin/videos/review')['open'];
    expect(array_column($open['stillLive'], 'title'))->toBe($hasTwin ? [$live->title] : [])
        ->and($open['page'])->toEndWith("/admin/videos/{$video->id}");
    if ($hasTwin) {
        expect($open['stillLive'][0]['href'])->toEndWith("/admin/videos/{$live->id}");
    }

    $answer = VideoFixtures::send('POST', "/admin/videos/{$video->id}/review", VideoVisits::approval($video, ['decision' => 'sent_back', 'note' => 'Please send another film', 'person_shown' => true]));
    $answer->assertStatus(303);
    expect((string) $answer->headers->get('Location'))->toEndWith($hasTwin ? "/admin/videos/{$video->id}" : '/admin/videos/review')
        ->and(array_column(knownFilmPage($video)['personShown']['stillLive'], 'title'))->toBe($hasTwin ? [$live->title] : [])
        ->and($live->refresh()->status)->toBe('published');
})->with(['with a twin' => true, 'without one' => false]);

it('goes on with what waits after every other answer, also when the film is live elsewhere', function (string $decision): void {
    knownFilmOfCompany();
    $video = knownFilmWaiting();
    $answer = VideoFixtures::send('POST', "/admin/videos/{$video->id}/review", VideoVisits::approval($video, ['decision' => $decision, 'note' => 'A word']));

    $answer->assertStatus(303);
    expect((string) $answer->headers->get('Location'))->toEndWith('/admin/videos/review');
})->with(['approved', 'sent_back']);
