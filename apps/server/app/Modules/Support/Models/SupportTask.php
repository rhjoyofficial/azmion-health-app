<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\SupportTaskFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A follow-up job for the support team (spec/02 support_tasks): care calls after a doctor emergency action
 * (FR-DPT-09), call-backs after a dropped call (FR-CALL-04), refund and data-request follow-ups. person_id and
 * booking_id point at other modules (Accounts, Booking), consult_id at Calls: uuid attributes (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $booking_id
 * @property string|null $consult_id
 * @property string|null $person_id
 * @property string $status
 * @property string|null $assigned_to
 * @property CarbonImmutable $due_at
 * @property string|null $outcome_note_enc
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property string|null $user_id
 * @property string|null $source_type
 * @property string|null $source_id
 * @property int $tries
 * @property CarbonImmutable|null $done_at
 * @property string|null $done_by
 * @property CarbonImmutable|null $late_told_at
 */
#[UseFactory(SupportTaskFactory::class)]
final class SupportTask extends Model
{
    /** @use HasFactory<SupportTaskFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'support_tasks';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'outcome_note_enc' => 'encrypted',
            'tries' => 'integer',
            'due_at' => 'immutable_datetime',
            'done_at' => 'immutable_datetime',
            'late_told_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> The login the task is about, for whoever has no person (plan-WP-15 decision 23). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
