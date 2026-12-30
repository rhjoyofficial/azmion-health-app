<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\PerkReturnFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What came back of the discounts of one basket for one cause, with or without a refund of money (plan-WP-14 decision 3). Only added,
 * never changed; tokens that come back stand in a new lot whose entry names this row.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string $kind
 * @property string $cause_ref
 * @property string|null $refund_id
 * @property int $tier_taka
 * @property int $coupon_taka
 * @property int $token_taka
 * @property int $tokens
 * @property CarbonImmutable $created_at
 */
#[UseFactory(PerkReturnFactory::class)]
final class PerkReturn extends Model
{
    /** @use HasFactory<PerkReturnFactory> */
    use HasFactory, ModuleRecord;

    public const null UPDATED_AT = null;

    protected $table = 'perk_returns';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tier_taka' => 'integer',
            'coupon_taka' => 'integer',
            'token_taka' => 'integer',
            'tokens' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
