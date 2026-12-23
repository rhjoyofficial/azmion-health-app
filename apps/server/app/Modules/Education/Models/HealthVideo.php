<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A general health video by a doctor or by the company (spec/02 health_videos, CR-11, FR-EDU-02 to 05). Not a health
 * record. What the database refuses (plan-WP-05 decision 13, R24):
 * - a row born in any status but `draft`, and any move outside the status machine (draft > processing > in_review |
 *   published | failed; in_review > published | rejected; published > unpublished; unpublished > in_review, or
 *   published for a company video; rejected > draft; failed > processing); a company video is never reviewed;
 * - `published` unless both renditions (standard and low_data) are ready;
 * - a reviewer who is the uploader; leaving review without a reviewer and a review time not before the submission;
 * - `is_public` on a video that is not published, or on a doctor's video nobody reviewed (plan-WP-10 decision 24);
 * - a change of publisher or uploader; a new source file outside draft and failed; deleting a published video.
 * The publisher line (name, BMDC) is read from the Doctors module at show time, never copied here.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $publisher_type
 * @property string|null $doctor_id
 * @property string $uploaded_by
 * @property string $topic_id
 * @property string $language
 * @property string $title
 * @property string|null $description
 * @property string|null $cover_file_id
 * @property string $source_file_id
 * @property int|null $duration_seconds
 * @property string $status
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $unpublished_at
 * @property string|null $reviewed_by
 * @property string|null $unpublished_by
 * @property string|null $review_note
 * @property string|null $unpublish_reason
 * @property int $play_count
 * @property bool $is_public
 * @property bool $is_sample
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(HealthVideoFactory::class)]
final class HealthVideo extends Model
{
    /** @use HasFactory<HealthVideoFactory> */
    use HasFactory, ModuleRecord;

    /** What a stream is: one MP4 file, never an HLS playlist (plan-WP-10 decision 24a). */
    public const string STREAM_MIME = 'video/mp4';

    protected $table = 'health_videos';

    protected $guarded = [];

    /** The id is the public address of the video: it must not tell when somebody uploaded it. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'play_count' => 'integer',
            'is_public' => 'boolean',
            'is_sample' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'unpublished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideoTopic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(HealthVideoTopic::class, 'topic_id');
    }

    /** @return HasMany<HealthVideoRendition, $this> */
    public function renditions(): HasMany
    {
        return $this->hasMany(HealthVideoRendition::class, 'video_id');
    }

    /** @return HasMany<HealthVideoReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(HealthVideoReport::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
