<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The three promises of whoever uploaded a film (plan-WP-23 decision 16): one row for each video, film and wording.
 * APPEND-ONLY: the database refuses UPDATE, DELETE and TRUNCATE; a sample video's rows go at sample:reset. Only taken_off_at is
 * written later, once and for good: staff took this film off (Actions\Staff\UnpublishVideo).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $video_id
 * @property string $user_id
 * @property string $source_file_id
 * @property string $wording_version
 * @property CarbonImmutable $accepted_at
 * @property CarbonImmutable|null $taken_off_at
 * @property CarbonImmutable $created_at
 */
final class HealthVideoStatement extends Model
{
    use ModuleRecord;

    protected $table = 'health_video_statements';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'accepted_at' => 'immutable_datetime',
            'taken_off_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
