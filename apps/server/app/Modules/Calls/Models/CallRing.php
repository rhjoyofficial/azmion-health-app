<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The doctor called (plan-WP-16 decision 16): one row for each ring, the proof of it. One rings at a time.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $call_session_id
 * @property string $rung_by
 * @property CarbonImmutable $rung_at
 * @property CarbonImmutable|null $sms_at
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable|null $declined_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class CallRing extends Model
{
    use ModuleRecord;

    protected $table = 'call_rings';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rung_at' => 'immutable_datetime',
            'sms_at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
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
