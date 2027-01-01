<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Education\Jobs\CleanVideoFilesJob;
use App\Modules\Education\Listeners\TakeOffVideosOfLeftDoctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Support\VideoFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/* What goes by itself and what waits (plan-WP-23 decisions 25 to 27). Now is 15 January 2027. */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function cleanRun(): void
{
    foreach (['unsent', 'off', 'original', 'reports', 'left'] as $what) {
        app()->call([new CleanVideoFilesJob($what), 'handle']);
    }
}

function cleanOld(HealthVideo $video, string $at = '2026-10-01 05:00:00+00'): HealthVideo
{
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['updated_at' => $at]));

    return $video->refresh();
}

function cleanIsThere(?string $fileId): bool
{
    return StoredFile::query()->findOrFail($fileId)->deleted_at === null;
}

it('deletes a video whole that was never sent and not touched for ninety days', function (): void {
    $old = cleanOld(VideoFixtures::video($this->doctor, 'ready'));
    $files = app(VideoFiles::class)->ofFilm($old);
    $fresh = cleanOld(VideoFixtures::video($this->doctor, 'ready'), '2026-11-01 05:00:00+00');
    $sent = cleanOld(VideoFixtures::video($this->doctor, 'in_review'));
    cleanRun();

    expect(HealthVideo::query()->pluck('id')->all())->toEqualCanonicalizing([$fresh->id, $sent->id])
        ->and(StoredFile::query()->whereIn('id', $files)->whereNull('deleted_at')->count())->toBe(0);
});

it('takes the files of a video that was sent back or taken off, and keeps its row', function (string $state): void {
    $video = cleanOld(VideoFixtures::video($this->doctor, $state));
    $files = app(VideoFiles::class)->ofFilm($video);
    cleanRun();

    expect($files)->not->toBe([])->and($video->refresh()->files_removed_at)->not->toBeNull()->and($video->status)->toBe($state)
        ->and(StoredFile::query()->whereIn('id', $files)->whereNull('deleted_at')->count())->toBe(0);
})->with(['rejected', 'unpublished']);

it('takes the original of a published video after ninety days, and the video goes on playing', function (): void {
    $old = VideoFixtures::approved($this->doctor, at: '2026-10-01 05:00:00+00');
    $new = VideoFixtures::approved($this->doctor, at: '2026-11-01 05:00:00+00');
    cleanRun();
    VideoFixtures::onApp();

    expect(cleanIsThere($old->source_file_id))->toBeFalse()->and($old->refresh()->source_removed_at)->not->toBeNull()
        ->and(cleanIsThere($new->source_file_id))->toBeTrue()
        ->and(VideoFixtures::send('POST', "/app/videos/{$old->id}/play")->getStatusCode())->toBe(200);
});

it('waits while a report is open, and goes on when it is answered', function (): void {
    $live = VideoFixtures::approved($this->doctor, at: '2026-10-01 05:00:00+00');
    $off = cleanOld(VideoFixtures::video($this->doctor, 'unpublished'));
    $reports = array_map(fn (HealthVideo $video): HealthVideoReport => HealthVideoReport::factory()->create(['video_id' => $video->id]), [$live, $off]);
    cleanRun();
    expect(cleanIsThere($live->source_file_id))->toBeTrue()->and($off->refresh()->files_removed_at)->toBeNull();

    foreach ($reports as $report) {
        $report->update(['status' => 'dismissed', 'handled_by' => AccessFixtures::staff()->id, 'handled_at' => $this->clock->now()]);
    }
    cleanRun();
    expect(cleanIsThere($live->source_file_id))->toBeFalse()->and($off->refresh()->files_removed_at)->not->toBeNull();
});

it('deletes a report two years after its answer, and never an open one', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    $staff = AccessFixtures::staff();
    $make = function (?string $answered) use ($video, $staff): string {
        $report = HealthVideoReport::factory()->create(['video_id' => $video->id, 'created_at' => '2024-01-01 05:00:00+00']);
        if ($answered !== null) {
            $report->update(['status' => 'dismissed', 'handled_by' => $staff->id, 'handled_at' => $answered]);
        }

        return $report->id;
    };
    $make('2025-01-10 05:00:00+00');
    $kept = [$make('2025-01-20 05:00:00+00'), $make(null)];
    cleanRun();

    expect(HealthVideoReport::query()->pluck('id')->all())->toEqualCanonicalizing($kept);
});

it('keeps the report of somebody under a legal hold, also of a login with their number, and writes a line for each that goes', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    [$staff, $free] = [AccessFixtures::staff(['OPS'], 'Rahima Khatun'), AccessFixtures::staff(['OPS'], 'Karim Ali')];
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($staff);
    $hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
    $make = function (string $reporter) use ($video, $free): string {
        $report = HealthVideoReport::factory()->create(['video_id' => $video->id, 'reporter_user_id' => $reporter, 'created_at' => '2024-01-01 05:00:00+00']);
        $report->update(['status' => 'dismissed', 'handled_by' => $free->id, 'handled_at' => '2025-01-10 05:00:00+00']);

        return $report->id;
    };
    [$held, $goes] = [[$make($patient->id), $make($staff->id)], $make($free->id)];
    cleanRun();
    expect(HealthVideoReport::query()->pluck('id')->all())->toEqualCanonicalizing($held);

    $hold->forceFill(['released_at' => $this->clock->now(), 'released_by' => $hold->getAttribute('placed_by'), 'release_reason' => 'The case is closed'])->save();
    cleanRun();
    cleanRun();
    expect(HealthVideoReport::query()->count())->toBe(0)
        ->and(DB::table('deletion_logs')->where('data_type', 'health_video_reports')->where('rule_key', 'retention.video_reports.years')->pluck('record_id')->all())->toEqualCanonicalizing([...$held, $goes]);
});

it('takes the videos of a doctor off who has left, in the name of the system, and leaves the others', function (): void {
    $video = VideoFixtures::approved($this->doctor, isPublic: true);
    $other = VideoFixtures::approved(VideoFixtures::doctor());
    app(TakeOffVideosOfLeftDoctor::class)->handle(new DoctorStatusChanged($this->doctor->id, 'approved', 'suspended'));
    expect($video->refresh()->status)->toBe('published');
    $this->doctor->forceFill(['status' => 'left', 'is_bookable' => false])->saveQuietly();
    app(TakeOffVideosOfLeftDoctor::class)->handle(new DoctorStatusChanged($this->doctor->id, 'suspended', 'left'));

    expect($video->refresh()->only(['status', 'is_public', 'unpublished_by']))->toBe(['status' => 'unpublished', 'is_public' => false, 'unpublished_by' => SystemActor::ID])
        ->and($video->unpublish_reason)->toContain('The doctor has left')
        ->and($other->refresh()->status)->toBe('published')
        ->and(VideoVisits::audits($video->id))->toBe(['video.taken_off_left']);
    Event::fake();
    event(new DoctorStatusChanged($this->doctor->id, 'suspended', 'left'));
    Event::assertListening(DoctorStatusChanged::class, TakeOffVideosOfLeftDoctor::class);
});

it('finds in the night the videos that the event has missed', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    $this->doctor->forceFill(['status' => 'left', 'is_bookable' => false])->saveQuietly();
    cleanRun();
    expect($video->refresh()->status)->toBe('unpublished');
});
