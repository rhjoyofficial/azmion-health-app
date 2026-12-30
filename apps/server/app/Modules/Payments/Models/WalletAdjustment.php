<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\WalletAdjustmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A wallet corrected by hand (plan-WP-13 decision 30): goodwill (`up`), or a mistake put right (`down`). The words why stand here and
 * nowhere else, so that they can go with the account of the payer.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $direction
 * @property int $amount_taka
 * @property string $reason
 * @property string $made_by
 * @property string|null $agreed_by
 * @property string $entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(WalletAdjustmentFactory::class)]
final class WalletAdjustment extends Model
{
    /** @use HasFactory<WalletAdjustmentFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'wallet_adjustments';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount_taka' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
