<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoEvent;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Models\HealthVideoTopic;
use App\Modules\Web\Models\AppVersion;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M15 app_versions and M16 health videos (spec/02 sections 16 and 17, CR-11), migration 2026_12_14_001800, as
 * plan-WP-05 decisions 13 to 15 and review R21 / R24 amend them:
 * - app_versions: versions are x.y.z, compared as numbers; one row per app and platform;
 * - health_videos: born draft, a status machine, a company video is never reviewed, the reviewer is not the uploader
 *   (R24), a video is published only when both renditions are ready, the publisher never changes. The state `ready` and
 *   everything WP-23 put on top stands in Wp23VideoSchemaTest;
 * - health_video_renditions of a published video are never deleted, never leave `ready`, never change file, and a
 *   rendition never changes video or kind (R24);
 * - health_video_reports: one open report per person per video, open -> dismissed | actioned, final after that;
 * - health_video_events: APPEND-ONLY, PARTITIONED monthly on occurred_at.
 * The publish / rendition race is proven on two committing connections at both isolation levels (last describe).
 */

function educationMissingId(): string
{
    return (string) Str::uuid7();
}

function educationStaffId(): string
{
    return User::factory()->kind('staff')->create()->id;
}

function educationVideoAt(string $status, string $publisher = 'doctor'): HealthVideo
{
    $factory = $publisher === 'company' ? HealthVideo::factory()->company() : HealthVideo::factory();

    return $factory->at($status)->create()->refresh();
}

/** @param array<string, mixed> $values */
function educationMove(HealthVideo $video, array $values): void
{
    // The query builder would cut a time to whole seconds without a zone; send microseconds and the offset.
    $values = array_map(fn (mixed $v): mixed => $v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s.uP') : $v, $values);
    DB::table('health_videos')->where('id', $video->id)->update($values);
}

/** The values a move into $status needs (published_at, reviewer, reason ...), so a test only varies the move itself. */
function educationMoveValues(string $status): array
{
    $now = CarbonImmutable::now();

    return match ($status) {
        'draft' => ['status' => 'draft', 'source_file_id' => null, 'duration_seconds' => null, 'reviewed_by' => null, 'reviewed_at' => null],
        'ready' => ['status' => 'ready', 'reviewed_by' => null, 'reviewed_at' => null],
        'failed' => ['status' => 'failed', 'fail_code' => 'damaged'],
        'in_review' => ['status' => 'in_review', 'submitted_at' => $now->addSecond()],
        'published' => ['status' => 'published', 'published_at' => $now, 'reviewed_by' => educationStaffId(), 'reviewed_at' => $now->addMinutes(2)],
        'rejected' => ['status' => 'rejected', 'reviewed_by' => educationStaffId(), 'reviewed_at' => $now->addMinutes(2), 'review_note' => 'Please cite a source'],
        'unpublished' => ['status' => 'unpublished', 'unpublished_at' => $now, 'unpublished_by' => educationStaffId(), 'unpublish_reason' => 'Outdated advice'],
        default => ['status' => $status],
    };
}

describe('app_versions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => AppVersion::factory()->create($values), $constraint);
    })->with([
        'unknown app' => [['app' => 'partner_app'], 'app_versions_app_check'],
        'unknown platform' => [['platform' => 'web'], 'app_versions_platform_check'],
        'latest not x.y.z' => [['latest_version' => '1.2'], 'app_versions_latest_version_check'],
        'latest with a letter' => [['latest_version' => 'v1.2.0'], 'app_versions_latest_version_check'],
        'minimum not x.y.z' => [['min_supported_version' => '1.0.0-beta'], 'app_versions_min_supported_version_check'],
        'minimum above latest' => [['min_supported_version' => '2.0.0', 'latest_version' => '1.9.9'], 'app_versions_min_not_above_latest_check'],
        'store link not https' => [['store_url' => 'http://play.google.com/store/apps/details?id=x'], 'app_versions_store_url_check'],
    ]);

    it('keeps one row per app and platform', function (): void {
        AppVersion::factory()->create(['app' => 'patient_app', 'platform' => 'android']);

        schemaRefuses(fn () => AppVersion::factory()->create(['app' => 'patient_app', 'platform' => 'android']), 'app_versions_app_platform_unique');
        schemaAccepts(fn () => AppVersion::factory()->create(['app' => 'patient_app', 'platform' => 'ios']));
        schemaAccepts(fn () => AppVersion::factory()->create(['app' => 'doctor_app', 'platform' => 'android']));
    });

    it('compares versions as numbers, not as text, and accepts a minimum equal to the latest', function (): void {
        // As text '1.10.0' < '1.9.0'; as numbers 1.9.0 < 1.10.0.
        schemaAccepts(fn () => AppVersion::factory()->create(['app' => 'patient_app', 'platform' => 'android', 'min_supported_version' => '1.9.0', 'latest_version' => '1.10.0']));
        schemaAccepts(fn () => AppVersion::factory()->create(['app' => 'doctor_app', 'platform' => 'ios', 'min_supported_version' => '3.0.12', 'latest_version' => '3.0.12', 'store_url' => null]));
        schemaRefuses(fn () => AppVersion::factory()->create(['app' => 'doctor_app', 'platform' => 'android', 'min_supported_version' => '1.10.0', 'latest_version' => '1.9.0']), 'app_versions_min_not_above_latest_check');
    });

    it('takes a very long version number without an overflow error', function (): void {
        schemaRefuses(fn () => AppVersion::factory()->create(['min_supported_version' => '99999999999999999999.0.0', 'latest_version' => '1.0.0']), 'app_versions_min_not_above_latest_check');
    });
});

describe('health_video_topics', function (): void {
    it('keeps keys unique and well formed', function (): void {
        HealthVideoTopic::factory()->create(['key' => 'diabetes']);

        schemaRefuses(fn () => HealthVideoTopic::factory()->create(['key' => 'diabetes']), 'health_video_topics_key_unique');
        schemaRefuses(fn () => HealthVideoTopic::factory()->create(['key' => 'Heart Health']), 'health_video_topics_key_check');
        schemaAccepts(fn () => HealthVideoTopic::factory()->create(['key' => 'sample_heart_health']));
    });

    it('keeps each name once, without looking at case, spaces and the way a letter is stored', function (): void {
        HealthVideoTopic::factory()->create(['name_bn' => "হৃদরো\u{09DF} ও রক্ত", 'name_en' => 'Heart and blood']);

        schemaRefuses(fn () => HealthVideoTopic::factory()->create(['name_en' => 'HEART and  blood']), 'health_video_topics_name_en_unique');
        schemaRefuses(fn () => HealthVideoTopic::factory()->create(['name_bn' => "হৃদরো\u{09AF}\u{09BC} ওরক্ত"]), 'health_video_topics_name_bn_unique');
        schemaAccepts(fn () => HealthVideoTopic::factory()->create(['name_bn' => 'হৃদরোগ', 'name_en' => 'Heart']));
    });

    it('cannot remove a topic a video points at (RESTRICT); an unused topic may go (sample reset)', function (): void {
        $used = HealthVideo::factory()->create()->topic_id;
        $unused = HealthVideoTopic::factory()->create();

        schemaRefuses(fn () => HealthVideoTopic::query()->whereKey($used)->delete(), 'health_videos_topic_id_foreign');
        schemaAccepts(fn () => $unused->delete());
    });
});

describe('health_videos: values', function (): void {
    it('refuses values outside the spec rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => HealthVideo::factory()->create($values()), $constraint);
    })->with([
        'unknown publisher type' => [fn (): array => ['publisher_type' => 'partner', 'doctor_id' => null], 'health_videos_publisher_type_check'],
        'doctor video without a doctor' => [fn (): array => ['doctor_id' => null], 'health_videos_doctor_check'],
        'company video with a doctor' => [fn (): array => ['publisher_type' => 'company'], 'health_videos_doctor_check'],
        'unknown language' => [fn (): array => ['language' => 'fr'], 'health_videos_language_check'],
        'title too short' => [fn (): array => ['title' => 'ab'], 'health_videos_title_check'],
        'title too long' => [fn (): array => ['title' => str_repeat('a', 121)], 'health_videos_title_check'],
        'unknown status' => [fn (): array => ['status' => 'archived'], 'health_videos_status_check'],
        'zero duration' => [fn (): array => ['duration_seconds' => 0], 'health_videos_duration_seconds_check'],
        'negative play count' => [fn (): array => ['play_count' => -1], 'health_videos_play_count_check'],
        'missing topic' => [fn (): array => ['topic_id' => educationMissingId()], 'health_videos_topic_id_foreign'],
        'missing source file' => [fn (): array => ['source_file_id' => educationMissingId()], 'health_videos_source_file_id_foreign'],
        'missing cover file' => [fn (): array => ['cover_file_id' => educationMissingId()], 'health_videos_cover_file_id_foreign'],
        'missing doctor' => [fn (): array => ['doctor_id' => educationMissingId()], 'health_videos_doctor_id_foreign'],
        'missing uploader' => [fn (): array => ['uploaded_by' => educationMissingId()], 'health_videos_uploaded_by_foreign'],
    ]);

    it('accepts a title of 3 and of 120 characters and an unknown duration', function (): void {
        schemaAccepts(fn () => HealthVideo::factory()->create(['title' => 'abc', 'duration_seconds' => null]));
        schemaAccepts(fn () => HealthVideo::factory()->create(['title' => str_repeat('অ', 120), 'duration_seconds' => 1]));
    });

    it('never lets the uploader review their own video (R24)', function (): void {
        $video = educationVideoAt('in_review');

        $staff = educationStaffId();
        schemaRefuses(fn () => HealthVideo::factory()->company()->create(['uploaded_by' => $staff, 'reviewed_by' => $staff]), 'health_videos_reviewer_check');
        schemaRefuses(fn () => educationMove($video, ['reviewed_by' => $video->uploaded_by] + educationMoveValues('published')), 'health_videos_reviewer_check');
        schemaAccepts(fn () => educationMove($video, educationMoveValues('published')));
    });

    it('is created draft and nothing else, so no row skips the status machine', function (string $status): void {
        schemaRefuses(fn () => HealthVideo::factory()->create(['status' => $status]), "a health video is created draft, not {$status}");
    })->with(['processing', 'in_review', 'published', 'rejected', 'unpublished', 'failed']);

    it('needs the fields each state stands for', function (string $from, Closure $values, string $constraint): void {
        $video = educationVideoAt($from);
        // So the publish rule (a trigger, checked before any CHECK) is met and the CHECK under test speaks.
        HealthVideoFactory::readyRenditions($video);

        schemaRefuses(fn () => educationMove($video, $values()), $constraint);
    })->with([
        'in review without submitted_at' => ['ready', fn (): array => ['status' => 'in_review'], 'health_videos_in_review_check'],
        'published without published_at' => ['in_review', fn (): array => ['published_at' => null] + educationMoveValues('published'), 'health_videos_published_check'],
        'rejected without a note' => ['in_review', fn (): array => ['review_note' => null] + educationMoveValues('rejected'), 'health_videos_review_note_check'],
        'unpublished without unpublished_at' => ['published', fn (): array => ['unpublished_at' => null] + educationMoveValues('unpublished'), 'health_videos_unpublished_check'],
        'unpublished without unpublished_by' => ['published', fn (): array => ['unpublished_by' => null] + educationMoveValues('unpublished'), 'health_videos_unpublished_check'],
        'unpublished without a reason' => ['published', fn (): array => ['unpublish_reason' => null] + educationMoveValues('unpublished'), 'health_videos_unpublish_reason_check'],
    ]);

    it('keeps the indexes the spec asks for, the trigram search index included', function (): void {
        $indexes = DB::table('pg_indexes')->where('tablename', 'health_videos')->pluck('indexdef', 'indexname')->all();

        expect($indexes['health_videos_status_topic_language_published_index'] ?? '')->toContain('(status, topic_id, language, published_at DESC)')
            ->and($indexes['health_videos_doctor_created_index'] ?? '')->toContain('(doctor_id, created_at DESC)')
            ->and($indexes['health_videos_review_queue_index'] ?? '')->toContain("WHERE (status = 'in_review'::text)")
            ->and($indexes['health_videos_title_nfc_trgm_index'] ?? '')->toContain('gin (NORMALIZE(title, NFC) gin_trgm_ops)');
    });
});

describe('health_videos: status machine', function (): void {
    it('allows each move of the machine', function (string $from, string $to, string $publisher): void {
        $video = educationVideoAt($from, $publisher);
        if (in_array($to, ['ready', 'published'], true) && $video->renditions()->where('status', 'ready')->count() < 2) {
            HealthVideoFactory::readyRenditions($video);
        }

        schemaAccepts(fn () => educationMove($video, educationMoveValues($to) + ($from === 'failed' ? ['fail_code' => null] : [])));

        expect($video->fresh()?->status)->toBe($to);
    })->with([
        'draft to processing' => ['draft', 'processing', 'doctor'],
        'processing to ready (doctor)' => ['processing', 'ready', 'doctor'],
        'ready to in review (doctor)' => ['ready', 'in_review', 'doctor'],
        'processing to published (company)' => ['processing', 'published', 'company'],
        'processing to failed' => ['processing', 'failed', 'doctor'],
        'in review to published' => ['in_review', 'published', 'doctor'],
        'in review to rejected' => ['in_review', 'rejected', 'doctor'],
        'published to unpublished' => ['published', 'unpublished', 'doctor'],
        'unpublished to ready (doctor)' => ['unpublished', 'ready', 'doctor'],
        'unpublished to published (company, no review)' => ['unpublished', 'published', 'company'],
        'rejected to draft' => ['rejected', 'draft', 'doctor'],
        'failed to processing' => ['failed', 'processing', 'doctor'],
    ]);

    it('refuses every move outside the machine', function (string $from, string $to, string $publisher): void {
        $video = educationVideoAt($from, $publisher);
        HealthVideoFactory::readyRenditions($video);

        schemaRefuses(fn () => educationMove($video, educationMoveValues($to)), "health video {$video->id} may not move from {$from} to {$to}");
    })->with([
        'draft to published' => ['draft', 'published', 'company'],
        'draft to in review' => ['draft', 'in_review', 'doctor'],
        'processing to in review (it goes through ready)' => ['processing', 'in_review', 'doctor'],
        'processing to published (a doctor sends it)' => ['processing', 'published', 'doctor'],
        'processing to rejected' => ['processing', 'rejected', 'doctor'],
        'processing to unpublished' => ['processing', 'unpublished', 'doctor'],
        'in review to unpublished' => ['in_review', 'unpublished', 'doctor'],
        'in review to draft' => ['in_review', 'draft', 'doctor'],
        'published to draft' => ['published', 'draft', 'doctor'],
        'published to in review' => ['published', 'in_review', 'doctor'],
        'published to rejected' => ['published', 'rejected', 'doctor'],
        'unpublished to published (doctor needs review)' => ['unpublished', 'published', 'doctor'],
        'unpublished to in review (it goes through ready)' => ['unpublished', 'in_review', 'doctor'],
        'rejected to published' => ['rejected', 'published', 'doctor'],
        'rejected to in review' => ['rejected', 'in_review', 'doctor'],
        'failed to published' => ['failed', 'published', 'company'],
        'an unknown status' => ['draft', 'archived', 'doctor'],
    ]);

    it('never sends a company video to review', function (string $from): void {
        $video = educationVideoAt($from, 'company');

        schemaRefuses(fn () => educationMove($video, educationMoveValues('in_review')), 'a company video is never reviewed');
    })->with(['processing', 'unpublished']);

    it('needs a reviewer and a review time newer than the submission to leave review', function (): void {
        $video = educationVideoAt('in_review');
        HealthVideoFactory::readyRenditions($video);
        $submitted = $video->submitted_at;
        expect($submitted)->toBeInstanceOf(CarbonImmutable::class);

        schemaRefuses(fn () => educationMove($video, ['reviewed_by' => null] + educationMoveValues('published')), 'leaving review needs reviewed_by and a reviewed_at not before submitted_at');
        schemaRefuses(fn () => educationMove($video, ['reviewed_at' => null] + educationMoveValues('rejected')), 'leaving review needs reviewed_by and a reviewed_at not before submitted_at');
        schemaRefuses(fn () => educationMove($video, ['reviewed_at' => $submitted->subSecond()] + educationMoveValues('published')), 'leaving review needs reviewed_by and a reviewed_at not before submitted_at');
        schemaAccepts(fn () => educationMove($video, ['reviewed_at' => $submitted] + educationMoveValues('published')));
    });

    it('needs a fresh submission time on every new review round, so an old review cannot pass the new upload', function (): void {
        $video = educationVideoAt('rejected');
        educationMove($video, educationMoveValues('ready'));
        $old = $video->fresh()?->submitted_at;
        expect($old)->toBeInstanceOf(CarbonImmutable::class);

        schemaRefuses(fn () => educationMove($video, ['status' => 'in_review']), 'entering review needs a new submitted_at');
        schemaRefuses(fn () => educationMove($video, ['status' => 'in_review', 'submitted_at' => $old?->subMinute()]), 'entering review needs a new submitted_at');

        // The review of round one is gone from the row: without a new one leaving review is refused.
        educationMove($video, ['status' => 'in_review', 'submitted_at' => CarbonImmutable::now()->addHour()]);
        schemaRefuses(fn () => educationMove($video, ['status' => 'published', 'published_at' => CarbonImmutable::now()]), 'leaving review needs reviewed_by and a reviewed_at not before submitted_at');
    });

    it('never changes the publisher or the uploader; the film arrives once, in processing', function (): void {
        $video = educationVideoAt('processing');
        $doctor = Doctor::factory()->create();

        schemaRefuses(fn () => educationMove($video, ['doctor_id' => $doctor->id]), 'health_videos: publisher_type, doctor_id and uploaded_by never change');
        schemaRefuses(fn () => educationMove($video, ['publisher_type' => 'company', 'doctor_id' => null]), 'health_videos: publisher_type, doctor_id and uploaded_by never change');
        schemaRefuses(fn () => educationMove($video, ['uploaded_by' => educationStaffId()]), 'health_videos: publisher_type, doctor_id and uploaded_by never change');
        foreach (['draft', 'processing', 'failed', 'ready', 'in_review', 'published'] as $status) {
            $locked = educationVideoAt($status);
            schemaRefuses(fn () => educationMove($locked, ['source_file_id' => HealthVideoFactory::sampleFileId()]), 'health_videos: the film arrives once, in processing, and goes only when another film is chosen');
        }
    });
});

describe('health_videos: both renditions ready before publishing', function (): void {
    it('refuses to publish unless both renditions are ready', function (string $publisher, Closure $streams): void {
        $video = educationVideoAt('processing', $publisher);
        $streams($video);

        schemaRefuses(fn () => educationMove($video, educationMoveValues('published')), 'cannot be published: both renditions (standard and low_data) must be ready');
    })->with([
        'no rendition' => ['company', fn (HealthVideo $v) => null],
        'only the standard one, ready' => ['company', fn (HealthVideo $v) => HealthVideoRendition::factory()->ready()->create(['video_id' => $v->id])],
        'low data still processing' => ['company', function (HealthVideo $v): void {
            HealthVideoRendition::factory()->ready()->create(['video_id' => $v->id]);
            HealthVideoRendition::factory()->lowData()->create(['video_id' => $v->id]);
        }],
        'standard failed' => ['company', function (HealthVideo $v): void {
            HealthVideoRendition::factory()->create(['video_id' => $v->id, 'status' => 'failed', 'error' => 'encoder crashed']);
            HealthVideoRendition::factory()->lowData()->ready()->create(['video_id' => $v->id]);
        }],
    ]);

    it('checks the renditions again when the company publishes a video again', function (): void {
        $video = educationVideoAt('unpublished', 'company');
        $video->renditions()->where('kind', 'low_data')->sole()->delete();

        schemaRefuses(fn () => educationMove($video, educationMoveValues('published')), 'both renditions (standard and low_data) must be ready');
        HealthVideoRendition::factory()->lowData()->ready()->create(['video_id' => $video->id]);
        schemaAccepts(fn () => educationMove($video, educationMoveValues('published')));
    });

    it('cannot delete a published video (it leaves by unpublish); a draft goes with its renditions (CASCADE)', function (): void {
        $published = educationVideoAt('published');
        $draft = educationVideoAt('draft');
        HealthVideoRendition::factory()->create(['video_id' => $draft->id]);

        schemaRefuses(fn () => $published->delete(), "health video {$published->id} is published: unpublish it before it can be removed");
        schemaAccepts(fn () => $draft->delete());

        expect(HealthVideoRendition::query()->where('video_id', $draft->id)->count())->toBe(0);
    });

    it('cannot remove a doctor, a file or a reported video that videos and reports point at (RESTRICT)', function (): void {
        $video = educationVideoAt('published');
        $report = HealthVideoReport::factory()->create(['video_id' => $video->id]);
        $draft = educationVideoAt('draft');

        schemaRefuses(fn () => Doctor::query()->whereKey($video->doctor_id)->delete(), 'health_videos_doctor_id_foreign');
        schemaRefuses(fn () => DB::table('files')->where('id', $draft->source_file_id)->delete(), 'health_videos_source_file_id_foreign');
        educationMove($video, educationMoveValues('unpublished'));
        schemaRefuses(fn () => HealthVideo::query()->whereKey($report->video_id)->delete(), 'health_video_reports_video_id_foreign');
    });
});

describe('health_video_renditions', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => HealthVideoRendition::factory()->create($values), $constraint);
    })->with([
        'unknown kind' => [['kind' => 'hd'], 'health_video_renditions_kind_check'],
        'unknown status' => [['status' => 'queued'], 'health_video_renditions_status_check'],
        'zero height' => [['height' => 0], 'health_video_renditions_height_check'],
        'zero bitrate' => [['bitrate_kbps' => 0], 'health_video_renditions_bitrate_kbps_check'],
        'ready without a playlist file' => [['status' => 'ready', 'file_id' => null], 'health_video_renditions_ready_file_check'],
        'failed without an error' => [['status' => 'failed', 'error' => null], 'health_video_renditions_failed_error_check'],
        'missing video' => [['video_id' => educationMissingId()], 'health_video_renditions_video_id_foreign'],
        'missing file' => [['file_id' => educationMissingId()], 'health_video_renditions_file_id_foreign'],
    ]);

    it('keeps one rendition per kind per video', function (): void {
        $video = HealthVideo::factory()->create();
        HealthVideoRendition::factory()->create(['video_id' => $video->id]);

        schemaRefuses(fn () => HealthVideoRendition::factory()->create(['video_id' => $video->id]), 'health_video_renditions_video_kind_unique');
        schemaAccepts(fn () => HealthVideoRendition::factory()->lowData()->create(['video_id' => $video->id]));
    });

    it('never changes video or kind, whatever the video status (R24)', function (): void {
        $rendition = HealthVideoRendition::factory()->create();
        $other = HealthVideo::factory()->create();

        schemaRefuses(fn () => $rendition->fresh()?->update(['video_id' => $other->id]), 'health_video_renditions: video_id and kind never change');
        schemaRefuses(fn () => $rendition->fresh()?->update(['kind' => 'low_data']), 'health_video_renditions: video_id and kind never change');
    });

    it('guards the renditions of a published video: no delete, never leaves ready, no new file (R24)', function (): void {
        $video = educationVideoAt('published');
        $standard = $video->renditions()->where('kind', 'standard')->sole();

        schemaRefuses(fn () => $standard->fresh()?->delete(), "rendition {$standard->id} of published video {$video->id} cannot be deleted");
        schemaRefuses(fn () => $standard->fresh()?->update(['status' => 'failed', 'error' => 'disk lost']), 'a ready rendition of a published video cannot leave ready');
        schemaRefuses(fn () => $standard->fresh()?->update(['status' => 'processing']), 'a ready rendition of a published video cannot leave ready');
        schemaRefuses(fn () => $standard->fresh()?->update(['file_id' => HealthVideoFactory::sampleFileId()]), 'the playlist file of a published video never changes');
        schemaAccepts(fn () => $standard->fresh()?->update(['bitrate_kbps' => 2400]));
    });

    it('frees the renditions again once the video is unpublished', function (): void {
        $video = educationVideoAt('unpublished');
        $standard = $video->renditions()->where('kind', 'standard')->sole();
        $lowData = $video->renditions()->where('kind', 'low_data')->sole();

        schemaAccepts(fn () => $standard->fresh()?->update(['status' => 'processing', 'file_id' => HealthVideoFactory::sampleFileId()]));
        schemaAccepts(fn () => $lowData->fresh()?->delete());
    });

    it('refuses TRUNCATE of videos and renditions (it would skip the published-video rules)', function (string $table): void {
        schemaRefuses(fn () => DB::statement("TRUNCATE {$table} CASCADE"), "{$table}: TRUNCATE refused");
    })->with(['health_videos', 'health_video_renditions']);
});

describe('health_video_reports', function (): void {
    it('refuses values outside the spec rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => HealthVideoReport::factory()->create($values()), $constraint);
    })->with([
        'unknown reason' => [fn (): array => ['reason' => 'spam'], 'health_video_reports_reason_check'],
        'note over 500 characters' => [fn (): array => ['note' => str_repeat('a', 501)], 'health_video_reports_note_check'],
        'unknown status' => [fn (): array => ['status' => 'closed'], 'health_video_reports_status_check'],
        'missing video' => [fn (): array => ['video_id' => educationMissingId()], 'health_video_reports_video_id_foreign'],
        'missing reporter' => [fn (): array => ['reporter_user_id' => educationMissingId()], 'health_video_reports_reporter_user_id_foreign'],
        'open with a handled time' => [fn (): array => ['handled_at' => CarbonImmutable::now()], 'health_video_reports_open_check'],
    ]);

    it('is created open', function (string $status): void {
        schemaRefuses(fn () => HealthVideoReport::factory()->create(['status' => $status, 'handled_at' => CarbonImmutable::now(), 'handled_by' => educationStaffId()]), "a video report is created open, not {$status}");
    })->with(['dismissed', 'actioned']);

    it('keeps one open report per person per video; a handled one frees the next', function (): void {
        $report = HealthVideoReport::factory()->create();
        $again = ['video_id' => $report->video_id, 'reporter_user_id' => $report->reporter_user_id];

        schemaRefuses(fn () => HealthVideoReport::factory()->create($again), 'health_video_reports_one_open_unique');
        $report->update(['status' => 'dismissed', 'handled_at' => CarbonImmutable::now(), 'handled_by' => educationStaffId()]);
        schemaAccepts(fn () => HealthVideoReport::factory()->create($again));
    });

    it('moves open to dismissed or actioned only, with who and when, and is final after that', function (): void {
        $report = HealthVideoReport::factory()->create();
        $handled = fn (string $status): array => ['status' => $status, 'handled_at' => CarbonImmutable::now(), 'handled_by' => educationStaffId()];

        schemaRefuses(fn () => $report->fresh()?->update(['status' => 'dismissed', 'handled_at' => CarbonImmutable::now()]), 'handling a video report needs handled_by');
        schemaRefuses(fn () => $report->fresh()?->update(['status' => 'dismissed', 'handled_by' => educationStaffId()]), 'health_video_reports_handled_check');
        schemaAccepts(fn () => $report->fresh()?->update($handled('actioned') + ['action_note' => 'Video unpublished']));
        schemaRefuses(fn () => $report->fresh()?->update($handled('dismissed')), "video report {$report->id} is actioned: it is final");
        schemaRefuses(fn () => $report->fresh()?->update(['status' => 'open', 'handled_at' => null]), "video report {$report->id} is actioned: it is final");
        schemaRefuses(fn () => $report->fresh()?->update(['action_note' => 'changed later']), "video report {$report->id} is actioned: it is final");
    });

    it('never changes the video, reporter, reason or note of a report', function (array $values): void {
        $report = HealthVideoReport::factory()->create();

        schemaRefuses(fn () => $report->fresh()?->update($values), 'health_video_reports: video_id, reporter_user_id, reason and note never change');
    })->with([
        'video' => [fn (): array => ['video_id' => HealthVideo::factory()->create()->id]],
        'reporter' => [fn (): array => ['reporter_user_id' => User::factory()->create()->id]],
        'reason' => [['reason' => 'offensive']],
        'note' => [['note' => 'edited']],
    ]);

    it('lets a handled report lose its handler when that login is removed (SET NULL), and nothing else', function (): void {
        $handler = User::factory()->kind('staff')->create();
        $report = HealthVideoReport::factory()->create();
        $report->update(['status' => 'dismissed', 'handled_at' => CarbonImmutable::now(), 'handled_by' => $handler->id]);

        schemaRefuses(fn () => $report->fresh()?->update(['handled_by' => educationStaffId()]), "video report {$report->id} is dismissed: it is final");
        schemaAccepts(fn () => DB::table('users')->where('id', $handler->id)->delete());

        expect($report->fresh()?->handled_by)->toBeNull()
            ->and($report->fresh()?->status)->toBe('dismissed');
    });

    it('keeps the reports queue index', function (): void {
        $indexes = DB::table('pg_indexes')->where('tablename', 'health_video_reports')->pluck('indexdef', 'indexname')->all();

        expect($indexes['health_video_reports_status_created_index'] ?? '')->toContain('(status, created_at)')
            ->and($indexes['health_video_reports_one_open_unique'] ?? '')->toContain("WHERE (status = 'open'::text)");
    });
});

describe('health_video_events', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => HealthVideoEvent::factory()->create($values), $constraint);
    })->with([
        'unknown event' => [['event' => 'pause'], 'health_video_events_event_check'],
        'unknown surface' => [['surface' => 'doctor_app'], 'health_video_events_surface_check'],
    ]);

    it('is partitioned monthly on occurred_at with no default partition and sits in the scheduled run', function (): void {
        $partitioned = DB::selectOne("SELECT pg_get_partkeydef(c.oid) AS key, p.partdefid AS def FROM pg_partitioned_table p
            JOIN pg_class c ON c.oid = p.partrelid WHERE c.relname = 'health_video_events'");

        expect($partitioned?->key)->toBe('RANGE (occurred_at)')
            ->and((int) $partitioned?->def)->toBe(0)
            ->and(config('core.partitions.tables'))->toHaveKey('health_video_events', 'occurred_at')
            ->and(app(Partitions::class)->ensure('health_video_events', CarbonImmutable::parse('2031-03-01'), CarbonImmutable::parse('2031-03-01')))
            ->toBe(['health_video_events_2031_03']);
    });

    it('puts an event on either side of a UTC month end in its own month', function (): void {
        app(Partitions::class)->ensure('health_video_events', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));
        foreach (['2027-01-31 23:59:59.999999+00', '2027-02-01 00:00:00+00'] as $at) {
            HealthVideoEvent::factory()->create(['occurred_at' => CarbonImmutable::parse($at)]);
        }

        $rows = DB::select('SELECT tableoid::regclass::text AS part FROM health_video_events ORDER BY occurred_at');
        expect(array_column($rows, 'part'))->toBe(['health_video_events_2027_01', 'health_video_events_2027_02']);
    });

    it('refuses an event for a month that has no partition', function (): void {
        expect(fn () => DB::transaction(fn () => HealthVideoEvent::factory()->create(['occurred_at' => CarbonImmutable::parse('2045-06-01 00:00:00+00')])))
            ->toThrow(QueryException::class, 'no partition of relation "health_video_events" found for row');
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE refused on the table and on a month', function (): void {
        $event = HealthVideoEvent::factory()->create();
        $month = Partitions::nameFor('health_video_events', CarbonImmutable::parse((string) $event->occurred_at));

        schemaRefuses(fn () => DB::table('health_video_events')->where('id', $event->id)->update(['event' => 'complete']), 'append-only table');
        schemaRefuses(fn () => DB::table('health_video_events')->where('id', $event->id)->delete(), 'append-only table');
        schemaRefuses(fn () => DB::statement('TRUNCATE health_video_events'), 'table health_video_events: TRUNCATE refused');
        schemaRefuses(fn () => DB::statement("TRUNCATE {$month}"), "table {$month}: TRUNCATE refused");
    });

    it('gives a new month the key, the time index and the append-only triggers', function (): void {
        app(Partitions::class)->ensure('health_video_events', CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-05-01'));

        $indexes = DB::table('pg_indexes')->where('tablename', 'health_video_events_2031_05')->pluck('indexdef')->implode("\n");
        $triggers = DB::table('pg_trigger')->whereRaw("tgrelid = 'health_video_events_2031_05'::regclass")->pluck('tgname')->all();

        expect($indexes)->toContain('UNIQUE INDEX')->toContain('(id, occurred_at)')->toContain('USING brin (occurred_at)')
            ->and($triggers)->toContain('health_video_events_append_only')->toContain('no_truncate');
    });

    it('has no foreign keys (partitioned, decision 4) and no updated_at', function (): void {
        $foreign = DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid = 'health_video_events'::regclass AND contype = 'f'");
        $updated = DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'health_video_events' AND column_name = 'updated_at'");

        expect((int) $foreign)->toBe(0)->and((int) $updated)->toBe(0);
    });
});

/*
 * The publish rule under real concurrency (plan-WP-05 decision 13): two connections that really COMMIT, outside the
 * test's own transaction. Whichever side goes first, the other waits on the video row and is then refused (READ
 * COMMITTED) or gets a serialization error (REPEATABLE READ), so a video is never published with a stream that is not
 * ready. Committed rows are removed at the end (replica role skips the triggers for this cleanup session only).
 */
function educationRacePdo(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param list<mixed> $params */
function educationRaceRun(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->columnCount() > 0 ? $statement->fetchColumn() : $statement->rowCount();
}

/** Runs $sql, in the open transaction of $pdo or a new one, and returns the database error text, or null when it committed. */
function educationRaceTry(PDO $pdo, string $sql, array $params = []): ?string
{
    if (! $pdo->inTransaction()) {
        $pdo->beginTransaction();
    }
    try {
        educationRaceRun($pdo, $sql, $params);
        $pdo->commit();

        return null;
    } catch (PDOException $e) {
        $pdo->rollBack();

        return $e->getMessage();
    }
}

/** @return array{user: string, topic: string, file: string, video: string} a company video in processing with both renditions ready */
function educationRaceSeed(PDO $pdo): array
{
    $tag = Str::lower(Str::random(8));
    $ids = ['user' => educationRaceRun($pdo, "INSERT INTO users (account_kind, email) VALUES ('staff', ?) RETURNING id", ["race-video-{$tag}@example.test"])];
    $ids['file'] = educationRaceRun($pdo, "INSERT INTO files (bucket, object_key, mime, size_bytes, sha256, encryption)
        VALUES ('health-videos', ?, 'video/mp4', 1000, sha256(convert_to(?, 'UTF8')), 'bucket') RETURNING id", ["race/{$tag}.mp4", $tag]);
    $ids['topic'] = educationRaceRun($pdo, "INSERT INTO health_video_topics (key, name_en, name_bn, sort, is_active) VALUES (?, 'Race', 'রেস', 1, true) RETURNING id", ["race_{$tag}"]);
    $ids['video'] = educationRaceRun($pdo, "INSERT INTO health_videos (publisher_type, uploaded_by, topic_id, language, title, source_file_id, status, is_sample)
        VALUES ('company', ?, ?, 'bn', 'Race video', ?, 'draft', true) RETURNING id", [$ids['user'], $ids['topic'], $ids['file']]);
    educationRaceRun($pdo, "UPDATE health_videos SET status = 'processing' WHERE id = ?", [$ids['video']]);
    foreach ([['standard', 720, 2500], ['low_data', 360, 800]] as [$kind, $height, $bitrate]) {
        educationRaceRun($pdo, "INSERT INTO health_video_renditions (video_id, kind, file_id, height, bitrate_kbps, status)
            VALUES (?, ?, ?, ?, ?, 'ready')", [$ids['video'], $kind, $ids['file'], $height, $bitrate]);
    }

    /** @var array{user: string, topic: string, file: string, video: string} */
    return array_map('strval', $ids);
}

/** @param array{user: string, topic: string, file: string, video: string} $ids */
function educationRaceCleanup(PDO $pdo, array $ids): void
{
    $pdo->exec('SET session_replication_role = replica');
    educationRaceRun($pdo, 'DELETE FROM health_video_renditions WHERE video_id = ?', [$ids['video']]);
    educationRaceRun($pdo, 'DELETE FROM health_videos WHERE id = ?', [$ids['video']]);
    educationRaceRun($pdo, 'DELETE FROM health_video_topics WHERE id = ?', [$ids['topic']]);
    educationRaceRun($pdo, 'DELETE FROM files WHERE id = ?', [$ids['file']]);
    educationRaceRun($pdo, 'DELETE FROM users WHERE id = ?', [$ids['user']]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

const EDUCATION_RACE_PUBLISH = "UPDATE health_videos SET status = 'published', published_at = now() WHERE id = ?";
const EDUCATION_RACE_BREAK = "UPDATE health_video_renditions SET status = 'failed', error = 'encoder lost' WHERE video_id = ? AND kind = 'low_data'";

describe('health_videos: publish against a rendition leaving ready, two committing connections', function (): void {
    beforeEach(function (): void {
        $this->a = educationRacePdo('education_race_a');
        $this->b = educationRacePdo('education_race_b');
        $this->b->exec("SET lock_timeout = '300ms'");
        $this->ids = educationRaceSeed($this->a);
    });

    afterEach(function (): void {
        foreach (['a', 'b'] as $side) {
            if ($this->{$side}->inTransaction()) {
                $this->{$side}->rollBack();
            }
            $this->{$side}->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        educationRaceCleanup($this->a, $this->ids);
        DB::purge('education_race_a');
        DB::purge('education_race_b');
    });

    it('publish first: the rendition waits, then is refused or loses with a serialization error', function (string $isolation, string $loser): void {
        $this->b->exec("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
        $this->b->beginTransaction();
        educationRaceRun($this->b, 'SELECT 1 FROM health_videos WHERE id = ?', [$this->ids['video']]);

        $this->a->beginTransaction();
        educationRaceRun($this->a, EDUCATION_RACE_PUBLISH, [$this->ids['video']]);

        // B (snapshot taken before A's publish) waits on the video row.
        expect(educationRaceTry($this->b, EDUCATION_RACE_BREAK, [$this->ids['video']]))->toContain('lock timeout');
        $this->a->commit();

        $this->b->beginTransaction();
        if ($isolation === 'REPEATABLE READ') {
            educationRaceRun($this->b, 'SELECT 1');
            // A new snapshot now sees the publish, so the plain guard refuses; the serialization case is the next test.
        }
        expect(educationRaceTry($this->b, EDUCATION_RACE_BREAK, [$this->ids['video']]))->toContain($loser)
            ->and(educationRaceRun($this->a, "SELECT string_agg(status, ',' ORDER BY kind) FROM health_video_renditions WHERE video_id = ?", [$this->ids['video']]))->toBe('ready,ready');
    })->with([
        'read committed' => ['READ COMMITTED', 'a ready rendition of a published video cannot leave ready'],
        'repeatable read' => ['REPEATABLE READ', 'a ready rendition of a published video cannot leave ready'],
    ]);

    it('publish first at REPEATABLE READ with the old snapshot: the rendition side gets a serialization error', function (): void {
        $this->b->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->b->beginTransaction();
        educationRaceRun($this->b, 'SELECT 1 FROM health_videos WHERE id = ?', [$this->ids['video']]);

        $this->a->beginTransaction();
        educationRaceRun($this->a, EDUCATION_RACE_PUBLISH, [$this->ids['video']]);
        $this->a->commit();

        expect(educationRaceTry($this->b, EDUCATION_RACE_BREAK, [$this->ids['video']]))->toContain('could not serialize access')
            ->and(educationRaceRun($this->a, 'SELECT status FROM health_videos WHERE id = ?', [$this->ids['video']]))->toBe('published')
            ->and(educationRaceRun($this->a, "SELECT string_agg(status, ',' ORDER BY kind) FROM health_video_renditions WHERE video_id = ?", [$this->ids['video']]))->toBe('ready,ready');
    });

    it('rendition first: the publish waits, then is refused or loses with a serialization error', function (string $isolation, string $loser): void {
        $this->b->exec("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
        $this->b->beginTransaction();
        educationRaceRun($this->b, 'SELECT 1 FROM health_videos WHERE id = ?', [$this->ids['video']]);

        $this->a->beginTransaction();
        educationRaceRun($this->a, EDUCATION_RACE_BREAK, [$this->ids['video']]);
        $this->a->commit();

        // B's snapshot predates A's commit: at READ COMMITTED the publish statement sees the failed stream, at
        // REPEATABLE READ it hits the row A touched (the no-op UPDATE) and loses.
        expect(educationRaceTry($this->b, EDUCATION_RACE_PUBLISH, [$this->ids['video']]))->toContain($loser)
            ->and(educationRaceRun($this->a, 'SELECT status FROM health_videos WHERE id = ?', [$this->ids['video']]))->toBe('processing');
    })->with([
        'read committed' => ['READ COMMITTED', 'both renditions (standard and low_data) must be ready'],
        'repeatable read' => ['REPEATABLE READ', 'could not serialize access'],
    ]);

    it('rendition first, still open: the publish waits on the video row', function (): void {
        $this->a->beginTransaction();
        educationRaceRun($this->a, EDUCATION_RACE_BREAK, [$this->ids['video']]);

        expect(educationRaceTry($this->b, EDUCATION_RACE_PUBLISH, [$this->ids['video']]))->toContain('lock timeout');
        $this->a->commit();
        expect(educationRaceTry($this->b, EDUCATION_RACE_PUBLISH, [$this->ids['video']]))->toContain('both renditions (standard and low_data) must be ready');
    });
});
