<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Audit\AuditField;
use App\Core\Audit\DeclaresAuditFields;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One round of the approval of a doctor's video (plan-WP-23 decision 14): the version of the page the reviewer saw, the film,
 * the answer and what was ticked. The video keeps only its last answer; here every round stays.
 * APPEND-ONLY: the database refuses UPDATE, DELETE and TRUNCATE; a sample video's rows go at sample:reset.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $video_id
 * @property string $row_version
 * @property string $source_file_id
 * @property string $reviewer_id
 * @property string $decision
 * @property array<string, bool> $checks
 * @property string|null $note
 * @property CarbonImmutable $decided_at
 * @property CarbonImmutable $created_at
 */
final class HealthVideoReview extends Model implements DeclaresAuditFields
{
    use ModuleRecord;

    public const string APPROVED = 'approved';

    public const string SENT_BACK = 'sent_back';

    protected $table = 'health_video_reviews';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, AuditField> */
    public function auditFields(): array
    {
        return [
            'decision' => AuditField::Clear,
            'checks' => AuditField::Clear,
            'row_version' => AuditField::Clear,
            'note' => AuditField::Personal,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'checks' => 'array',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
