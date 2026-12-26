<?php

declare(strict_types=1);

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
