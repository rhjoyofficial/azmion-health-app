<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Education\Support\VideoStates;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A general health video by a doctor or by the company (spec/02 health_videos, CR-11, FR-EDU-02 to 05). Not a health
 * record. What the database refuses (migration 023000; the table of plan-WP-23 "States of a video"):
 * - a row born in any status but `draft`, and any move outside the table (Support\VideoStates holds the same table for PHP);
 * - a state after `processing` without a film; a new film anywhere but once in `processing`; leaving a film behind but on the
 *   way to `draft` ("another film"), which empties the film, its length, the cover and the subtitles;
 * - `ready`, `in_review` or `published` unless both renditions (standard and low_data) are ready, and any change of them there;
 * - a change of title, text, topic, language, cover, subtitles or speech of a doctor's video in `in_review` and `published`;
 * - a reviewer who is the uploader; leaving review without a reviewer, or without the same answer in health_video_reviews (asked
 *   at the end of the transaction); a review that stays on the row of a video on its way;
 * - `published` with a film that was marked "a person is shown", in this video or in another one with the same bytes;
 * - `published` without a review for a video that staff took off or sent back last (health_video_waits_for_person());
 * - `is_public` on a video that is not published, on a doctor's video nobody reviewed or whose doctor said no, and on one with
 *   speech and no subtitles;
 * - a change of publisher or uploader; deleting a published video; deleting one with a promise or a review (RESTRICT).
 * The version of the row (RowVersion) does not move for play_count, public_allowed and is_public: write those three with the
 * query builder and leave updated_at alone.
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
 * @property string|null $film_cover_file_id  the picture out of the film, kept while the film is
 * @property string|null $source_file_id
 * @property int|null $duration_seconds
 * @property string|null $caption_file_id
 * @property bool $has_speech
 * @property bool $public_allowed
 * @property string|null $fail_code
 * @property CarbonImmutable|null $source_removed_at
 * @property CarbonImmutable|null $files_removed_at
 * @property CarbonImmutable|null $person_shown_at
 * @property string|null $person_shown_reason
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
final class HealthVideo extends Model implements DeclaresAuditFields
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

    /**
     * The words somebody typed stay out of the audit in plain: a title can name an illness.
     *
     * @return array<string, AuditField>
     */
    public function auditFields(): array
    {
        return [
            'language' => AuditField::Clear,
            'fail_code' => AuditField::Clear,
            'public_allowed' => AuditField::Clear,
            'duration_seconds' => AuditField::Clear,
            'person_shown_at' => AuditField::Clear,
            'files_removed_at' => AuditField::Clear,
            // Not columns: what staff did with the very same film in another video (KnownFilm).
            'known_film' => AuditField::Clear,
            'known_film_video_id' => AuditField::Clear,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'play_count' => 'integer',
            'is_public' => 'boolean',
            'is_sample' => 'boolean',
            'has_speech' => 'boolean',
            'public_allowed' => 'boolean',
            'source_removed_at' => 'immutable_datetime',
            'files_removed_at' => 'immutable_datetime',
            'person_shown_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'unpublished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Nobody plays this film any more, neither the doctor nor the staff: its files were removed, or it shows a person who may not be
     * shown and they are about to be (plan-WP-23 decisions 26 and 31).
     */
    public function isFilmGone(): bool
    {
        return $this->person_shown_at !== null || $this->files_removed_at !== null;
    }

    /** May staff read what is in it? A doctor's video that was not sent is the doctor's own work (plan-WP-23 decision 32). */
    public function isOpenToStaff(): bool
    {
        return $this->publisher_type === 'company' || ! in_array($this->status, VideoStates::UNFINISHED, true);
    }

    /**
     * The same question for a list: with a filter that tells what is in a video, such as its topic.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpenToStaff(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('publisher_type', 'company')->orWhereNotIn('status', VideoStates::UNFINISHED));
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

    /** @return HasMany<HealthVideoUpload, $this> */
    public function uploads(): HasMany
    {
        return $this->hasMany(HealthVideoUpload::class, 'video_id');
    }

    /** @return HasMany<HealthVideoRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(HealthVideoRun::class, 'video_id');
    }

    /** @return HasMany<HealthVideoStatement, $this> */
    public function statements(): HasMany
    {
        return $this->hasMany(HealthVideoStatement::class, 'video_id');
    }

    /** @return HasMany<HealthVideoReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(HealthVideoReview::class, 'video_id');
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
