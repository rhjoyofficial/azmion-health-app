<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One making of the two versions of one film, up to three tries (plan-WP-23 decision 7, migration 023010). The database
 * allows one unfinished run for each video and ONE active run in the whole table: there is one folder and one cutter.
 * seconds: the length as the cutter read it before cutting; the time limit hangs on it, nobody is shown it.
 * ended_by: the member of staff who gave up, or empty.
 * Plain model (plan-WP-03 decision 8): no business rule here; EndFilmRun is the only code that ends a run.
 *
 * @property string $id
 * @property string $video_id
 * @property string $status
 * @property int $tries
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $cutting_at
 * @property CarbonImmutable|null $ended_at
 * @property string|null $ended_by
 * @property string|null $fail_code
 * @property int|null $seconds
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class HealthVideoRun extends Model
{
    use ModuleRecord;

    /** A film is in the folder, or on its way into or out of it. */
    public const array ACTIVE = ['fetching', 'cutting', 'checking'];

    public const array UNFINISHED = ['waiting', ...self::ACTIVE];

    public const int MAX_TRIES = 3;

    protected $table = 'health_video_runs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tries' => 'integer',
            'seconds' => 'integer',
            'started_at' => 'immutable_datetime',
            'cutting_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', self::ACTIVE);
    }

    /** @param  Builder<self>  $query */
    public function scopeUnfinished(Builder $query): void
    {
        $query->whereIn('status', self::UNFINISHED);
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}
