<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\CallDropFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dropped party in a call session (spec/02 call_drops, FR-CALL-04, DR-07). support_task_id (Support) and
 * refund_id (Payments) point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $call_session_id
 * @property string $party
 * @property CarbonImmutable $dropped_at
 * @property CarbonImmutable|null $reconnected_at
 * @property CarbonImmutable|null $hold_until
 * @property string|null $outcome
 * @property string|null $support_task_id
 * @property string|null $refund_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(CallDropFactory::class)]
final class CallDrop extends Model
{
    /** @use HasFactory<CallDropFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'call_drops';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'dropped_at' => 'immutable_datetime',
            'reconnected_at' => 'immutable_datetime',
            'hold_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CallSession, $this> */
    public function callSession(): BelongsTo
    {
        return $this->belongsTo(CallSession::class, 'call_session_id');
    }
}
