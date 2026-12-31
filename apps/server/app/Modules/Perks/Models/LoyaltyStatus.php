<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\LoyaltyStatusFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paying login's usage over the loyalty window and the tier it reached (spec/02 loyalty_status, FR-PAY-12). One
 * row per login; computed_at only moves forward, so a late recompute never overwrites a newer one; never deleted
 * (plan-WP-05 decision 8, R2).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property CarbonImmutable $computed_at
 * @property int $paid_consults_window
 * @property int $spend_taka_window
 * @property string|null $tier_id
 * @property string $user_id
 */
#[UseFactory(LoyaltyStatusFactory::class)]
final class LoyaltyStatus extends Model
{
    /** @use HasFactory<LoyaltyStatusFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'loyalty_status';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'spend_taka_window' => 'integer',
            'paid_consults_window' => 'integer',
            'computed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<LoyaltyTier, $this> */
    public function tier(): BelongsTo
    {
        return $this->belongsTo(LoyaltyTier::class, 'tier_id');
    }
}
