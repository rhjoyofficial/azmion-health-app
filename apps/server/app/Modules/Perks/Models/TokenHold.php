<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\TokenHoldFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tokens of one lot, put aside for one basket while its payment runs (plan-WP-14 decision 1). Closed once: `spent` when the basket is
 * settled, `let_go` when the attempt came to nothing. The database adds up lot and basket at COMMIT and stamps `closed_at`.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string $lot_id
 * @property int $tokens
 * @property string|null $closed_as
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(TokenHoldFactory::class)]
final class TokenHold extends Model
{
    /** @use HasFactory<TokenHoldFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'token_holds';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tokens' => 'integer',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TokenLot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(TokenLot::class, 'lot_id');
    }
}
