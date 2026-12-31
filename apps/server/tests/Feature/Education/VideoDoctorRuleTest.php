<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * A doctor's video is there only while its doctor may be booked (plan-WP-23 decisions 19 and 20): one rule, asked by every way in,
 * for guests and for patients, and at every piece of a film that plays already.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor(['title' => 'Dr.']);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['credentials_valid_until' => '2027-01-15']);
    $this->doctor->refresh();
    $this->video = VideoFixtures::approved($this->doctor, isPublic: true);
    $this->files = VideoVisits::realVersions($this->video);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @return array<string, bool> every way in to this video, for guests and for patients */
function videoRuleSeen(HealthVideo $video, string $fileId): array
{
    $seen = [];
    foreach (['guest' => ReadPublicVideos::class, 'patient' => ReadVideos::class] as $who => $class) {
        $reader = app($class);
        $seen += [
            "{$who} any" => $reader->any('bn'),
            "{$who} list" => array_column($reader->list('bn', null, null, null, 10)['videos'], 'id') === [$video->id],
            "{$who} search" => $reader->list('bn', null, mb_substr($video->title, 0, 10), null, 10)['videos'] !== [],
            "{$who} topics" => $reader->topics('bn') !== [],
            "{$who} page" => $reader->find($video->id, 'bn') !== null,
            "{$who} more" => $reader->more('0194b3a0-0000-7000-8000-0000000000aa', 'bn', 10) !== [],
            "{$who} piece" => $reader->playable($fileId),
            "{$who} cover and subtitles" => $reader->isShown($video->id),
        ];
    }

    return $seen + ['sitemap' => app(ReadPublicVideos::class)->sitemapEntries('bn') !== []];
}

it('hides the video on every way in while the doctor may not be booked, and shows it again', function (Closure $hide, Closure $putRight): void {
    expect(array_filter(videoRuleSeen($this->video, $this->files['standard']), fn (bool $isSeen): bool => ! $isSeen))->toBe([]);

    $hide($this->doctor);
    expect(array_filter(videoRuleSeen($this->video, $this->files['standard'])))->toBe([]);

    $putRight($this->doctor);
    expect(array_filter(videoRuleSeen($this->video, $this->files['standard']), fn (bool $isSeen): bool => ! $isSeen))->toBe([]);
})->with([
    'may not be booked' => [
        fn (Doctor $doctor) => DB::table('doctors')->where('id', $doctor->id)->update(['is_bookable' => false]),
        fn (Doctor $doctor) => DB::table('doctors')->where('id', $doctor->id)->update(['is_bookable' => true]),
    ],
    'the day after the registration' => [
        fn () => app(Clock::class)->advance('1 day'),
        fn (Doctor $doctor) => DB::table('doctors')->where('id', $doctor->id)->update(['credentials_valid_until' => '2030-01-15']),
    ],
    'the login is locked' => [
        fn (Doctor $doctor) => DB::table('users')->where('id', $doctor->user_id)->update(['status' => 'locked']),
        fn (Doctor $doctor) => DB::table('users')->where('id', $doctor->user_id)->update(['status' => 'active']),
    ],
]);

it('names the doctor with the number, for guests and for patients', function (): void {
    foreach ([ReadPublicVideos::class, ReadVideos::class] as $class) {
        expect(app($class)->list('bn', null, null, null, 10)['videos'][0]['publisher'])
            ->toBe(['name' => 'Dr. '.$this->doctor->full_name, 'bmdcNumber' => $this->doctor->bmdc_number], $class)
            ->and(app($class)->find($this->video->id, 'bn')['doctorId'])->toBe($this->doctor->id, $class);
    }
});

it('stops a film that plays at its next piece, for the patient and for the guest', function (): void {
    VideoFixtures::onApp();
    $patient = VideoFixtures::send('POST', "/app/videos/{$this->video->id}/play")->assertOk()->json('standard');
    $guest = str_replace('/app/', '/', (string) $patient);
    expect($patient)->toStartWith("/app/media/videos/{$this->files['standard']}?");
    test()->get($patient, ['Range' => 'bytes=0-1'])->assertStatus(206);
    // The address of the one audience is none for the other.
    test()->get($guest, ['Range' => 'bytes=0-1'])->assertForbidden();

    DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false]);
    test()->get($patient, ['Range' => 'bytes=0-1'])->assertNotFound();
    VideoFixtures::send('POST', "/app/videos/{$this->video->id}/play")->assertNotFound();
    VideoFixtures::send('POST', "/app/videos/{$this->video->id}/complete", ['quality' => 'standard'])->assertNotFound();
    test()->get("/app/videos/{$this->video->id}")->assertNotFound();

    DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => true]);
    test()->get($patient, ['Range' => 'bytes=0-1'])->assertStatus(206);
});

it('shows a patient what is published, public or not, and a guest only what is public', function (): void {
    $private = VideoFixtures::approved($this->doctor);
    $company = VideoFixtures::company('published', ['language' => 'bn']);
    DB::table('health_videos')->where('id', $company->id)->update(['published_at' => '2027-01-11 05:00:00+00']);
    VideoFixtures::company('unpublished');
    VideoFixtures::video($this->doctor, 'in_review');
    VideoFixtures::video($this->doctor, 'ready');

    expect(array_column(app(ReadVideos::class)->list('bn', null, null, null, 10)['videos'], 'id'))
        ->toEqualCanonicalizing([$this->video->id, $private->id, $company->id])
        ->and(array_column(app(ReadPublicVideos::class)->list('bn', null, null, null, 10)['videos'], 'id'))->toBe([$this->video->id]);
});

it('reads the doctors of a page in one query, however many there are', function (): void {
    foreach (range(1, 3) as $ignored) {
        VideoFixtures::approved(VideoFixtures::doctor());
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $shown = app(ReadVideos::class)->list('bn', null, null, null, 10)['videos'];
    $asked = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => preg_match('/^select (?:(?! from ).)* from "?doctors"? as/i', ltrim($sql)) === 1);
    DB::disableQueryLog();

    expect($shown)->toHaveCount(4)->and(count($asked))->toBeLessThanOrEqual(1);
});
