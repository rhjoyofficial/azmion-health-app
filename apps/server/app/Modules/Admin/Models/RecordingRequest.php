<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\RecordingRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request for a copy or a viewing of a consult recording (spec/02 recording_requests, FHIR Task, FR-ADM-05).
 * The database refuses an approver who is the requester, an approved / delivered / closed request without an
 * approver, and a replay that is not a copy of the requested recording (plan-WP-05 decisions 5, 12).
 * recording_id and replay_id point at Calls tables: uuid attributes (relations stay inside the module).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $recording_id
 * @property string $requested_by
 * @property string $requester_kind
 * @property string|null $reason_enc what the patient wrote; null after a deletion (ForgetWishes)
 * @property string $status
 * @property string|null $approved_by
 * @property string|null $delivered_by never the one who approved
 * @property string|null $decision_reason
 * @property string|null $delivery_method
 * @property string|null $replay_id
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(RecordingRequestFactory::class)]
final class RecordingRequest extends Model
{
    /** @use HasFactory<RecordingRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recording_requests';

    protected $guarded = [];

    protected $hidden = ['reason_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason_enc' => 'encrypted',
            'delivered_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
