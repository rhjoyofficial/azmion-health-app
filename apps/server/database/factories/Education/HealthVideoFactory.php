<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Models\HealthVideoTopic;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: a draft Bangla video by a sample doctor, uploaded by that doctor's login, with a source file row in the
 * `health-videos` bucket (no object in storage); somebody speaks in it. The database refuses any other birth status, so
 * `->at($status)` creates the draft and then walks the status machine to $status (adding both ready renditions on the way
 * to ready, for the company to published). A doctor's `published` came the short way, without a review; `unpublished` was
 * taken off by staff. `->company()` makes a company video uploaded by a staff login.
 *
 * @extends Factory<HealthVideo>
 */
final class HealthVideoFactory extends Factory
{
    protected $model = HealthVideo::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'publisher_type' => 'doctor',
            'doctor_id' => Doctor::factory(),
            'uploaded_by' => fn (array $attributes): string => self::uploaderFor($attributes['doctor_id'] ?? null),
            'topic_id' => HealthVideoTopic::factory(),
            'language' => 'bn',
            'title' => 'Sample: '.fake()->sentence(4),
            'description' => null,
            'cover_file_id' => null,
            'source_file_id' => fn (): string => self::sampleFileId(),
            'duration_seconds' => 180,
            'status' => 'draft',
            'play_count' => 0,
            'is_sample' => true,
        ];
    }

    /** A company video: no doctor, uploaded by a staff login (an admin or content editor). */
    public function company(): static
    {
        return $this->state(fn (array $attributes) => [
            'publisher_type' => 'company',
            'doctor_id' => null,
            'uploaded_by' => User::factory()->kind('staff'),
        ]);
    }

    /** Create as draft, then walk the status machine to $status (ready, in_review and rejected are doctor-only paths). */
    public function at(string $status): static
    {
        return $this->afterCreating(fn (HealthVideo $video) => self::walk($video, $status));
    }

    public static function walk(HealthVideo $video, string $to): void
    {
        $now = CarbonImmutable::now();
        if ($to === 'draft') {
            return;
        }
        $video->update(['status' => 'processing']);
        if ($to === 'processing') {
            return;
        }
        if ($to === 'failed') {
            $video->update(['status' => 'failed', 'fail_code' => 'damaged']);

            return;
        }
        self::readyRenditions($video);
        if ($video->publisher_type === 'doctor') {
            $video->update(['status' => 'ready']);
        }
        if ($to === 'ready') {
            return;
        }
        if ($to === 'published' || $to === 'unpublished') {
            $video->update(['status' => 'published', 'published_at' => $now]);
            if ($to === 'unpublished') {
                $video->update([
                    'status' => 'unpublished', 'unpublished_at' => $now, 'unpublished_by' => self::staffId(),
                    'unpublish_reason' => 'Sample: outdated advice',
                ]);
            }

            return;
        }
        $video->update(['status' => 'in_review', 'submitted_at' => $now->subMinute()]);
        if ($to === 'rejected') {
            // The answer and its row belong together (health_videos_answer_has_row).
            $review = HealthVideoReview::query()->create([
                'video_id' => $video->id, 'row_version' => 'sample', 'source_file_id' => $video->source_file_id, 'reviewer_id' => self::staffId(),
                'decision' => 'sent_back', 'checks' => ['sample' => true], 'note' => 'Sample: please cite a source', 'decided_at' => $now,
            ]);
            $video->update([
                'status' => 'rejected', 'reviewed_by' => $review->reviewer_id, 'reviewed_at' => $now,
                'review_note' => 'Sample: please cite a source',
            ]);
        }
    }

    /** Both renditions of $video, ready: a missing kind is created, an existing one is set ready. */
    public static function readyRenditions(HealthVideo $video): void
    {
        foreach (['standard', 'low_data'] as $kind) {
            $rendition = HealthVideoRendition::query()->where('video_id', $video->id)->where('kind', $kind)->first();
            if ($rendition === null) {
                $factory = HealthVideoRendition::factory()->ready();
                ($kind === 'low_data' ? $factory->lowData() : $factory)->create(['video_id' => $video->id]);
            } elseif ($rendition->status !== 'ready') {
                $rendition->update(['status' => 'ready', 'error' => null, 'file_id' => $rendition->file_id ?? self::sampleFileId()]);
            }
        }
    }

    /** A files row for a sample video or playlist in the health-videos bucket (no object in storage). */
    public static function sampleFileId(string $mime = 'video/mp4'): string
    {
        $id = (string) Str::uuid7();
        DB::table('files')->insert([
            // Made up here, so the scanner has nothing to say about it.
            'scan_state' => 'not_needed',
            'scan_next_at' => null,
            'id' => $id,
            'bucket' => 'health-videos',
            'object_key' => 'sample/'.$id.($mime === 'video/mp4' ? '.mp4' : '.m3u8'),
            'mime' => $mime,
            'size_bytes' => 4096,
            'sha256' => Bytea::literal(random_bytes(32)),
            'encryption' => 'bucket',
        ]);

        return $id;
    }

    /** The doctor's own login, or a staff login when there is no (known) doctor. */
    private static function uploaderFor(mixed $doctorId): string
    {
        $userId = is_string($doctorId) ? DB::table('doctors')->where('id', $doctorId)->value('user_id') : null;

        return is_string($userId) ? $userId : self::staffId();
    }

    private static function staffId(): string
    {
        return User::factory()->kind('staff')->create()->id;
    }
}
