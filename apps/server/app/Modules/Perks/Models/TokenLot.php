<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\TokenLotFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tokens earned in one go, for FIFO spend and expiry (spec/02 token_lots, FR-BNC-06, FR-PAY-12, CR-09). The journal
 * is the record; the database keeps every lot tied to its own token-book entry and cause, and at commit the lots of
 * a user add up to that user's T2000 balance (plan-WP-05 decision 6, R1). A lot is born full, only shrinks, and on
 * expiry stamps what it held (expired_tokens, expired_at). Never deleted. earned_entry_id points at the Core ledger,
 * source_checkout_id at Payments: uuid attributes. No taka value is stored: it is read at redeem (CR-09).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property int $amount
 * @property string|null $earn_rule_id
 * @property string $earned_entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 * @property int $remaining
 * @property string|null $shop_order_ref
 * @property string $source
 * @property string|null $source_checkout_id
 * @property string $user_id
 */
#[UseFactory(TokenLotFactory::class)]
final class TokenLot extends Model
{
    /** @use HasFactory<TokenLotFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'token_lots';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'remaining' => 'integer',
            'expired_tokens' => 'integer',
            'expires_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<TokenEarnRule, $this> */
    public function earnRule(): BelongsTo
    {
        return $this->belongsTo(TokenEarnRule::class, 'earn_rule_id');
    }
}
