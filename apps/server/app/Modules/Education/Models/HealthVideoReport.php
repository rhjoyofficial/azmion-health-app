<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoReportFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A viewer's report on a health video (spec/02 health_video_reports, FR-EDU-05). One open report per person per video.
 * Born open; open > dismissed | actioned with handled_by and handled_at, final after that (only the handler may become
 * empty when that login is removed). Video, reporter, reason and note never change.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $video_id
 * @property string $reporter_user_id
 * @property string $reason
 * @property string|null $note
 * @property string $status
 * @property string|null $handled_by
 * @property CarbonImmutable|null $handled_at
 * @property string|null $action_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(HealthVideoReportFactory::class)]
final class HealthVideoReport extends Model
{
    /** @use HasFactory<HealthVideoReportFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'health_video_reports';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'handled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }
}
