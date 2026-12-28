<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\WithdrawalRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor's request to be paid (spec/02 withdrawal_requests, FR-PAY-10, RT-10, RT-53): the ONLY way a doctor is
 * paid. One open request per doctor; an approved request carries its decider and approval entry (plan-WP-04 R2); it
 * names only the payout item that pays it (composite FK). doctor_id and approval_entry_id: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $doctor_id
 * @property int $amount_taka
 * @property int $available_at_request_taka
 * @property int $minimum_taka_snapshot
 * @property string $status
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $reject_reason
 * @property string|null $approval_entry_id
 * @property string|null $payout_item_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(WithdrawalRequestFactory::class)]
final class WithdrawalRequest extends Model
{
    /** @use HasFactory<WithdrawalRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'withdrawal_requests';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'available_at_request_taka' => 'integer',
            'minimum_taka_snapshot' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<PayoutItem, $this> */
    public function payoutItem(): BelongsTo
    {
        return $this->belongsTo(PayoutItem::class, 'payout_item_id');
    }
}
