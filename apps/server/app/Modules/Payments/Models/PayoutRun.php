<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PayoutRunFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A batch of approved withdrawal requests (spec/02 payout_runs, FR-PAY-07, RT-10), approved by a second person.
 * At commit its total equals the sum of its items; once approved the batch is frozen (plan-WP-04 R2).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property CarbonImmutable $scheduled_for
 * @property string $status
 * @property string $created_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $paid_at
 * @property int $total_taka
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PayoutRunFactory::class)]
final class PayoutRun extends Model
{
    /** @use HasFactory<PayoutRunFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'payout_runs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_date',
            'paid_at' => 'immutable_datetime',
            'total_taka' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return HasMany<PayoutItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PayoutItem::class, 'payout_run_id');
    }
}
