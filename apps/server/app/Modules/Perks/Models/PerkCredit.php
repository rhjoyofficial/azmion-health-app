<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\PerkCreditFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What the paid basket of a finished consult will earn (plan-WP-14 decision 6): it waits until the money is final (`ready_at`, which the
 * database works out), then it is counted once, or dropped when all of the money went back.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $checkout_id
 * @property string $user_id
 * @property string|null $earn_rule_id
 * @property CarbonImmutable $consult_ended_at
 * @property CarbonImmutable $ready_at
 * @property string $state
 * @property int|null $base_taka
 * @property int|null $tokens
 * @property CarbonImmutable|null $counted_at
 */
#[UseFactory(PerkCreditFactory::class)]
final class PerkCredit extends Model
{
    /** @use HasFactory<PerkCreditFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'perk_credits';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'consult_ended_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'base_taka' => 'integer',
            'tokens' => 'integer',
            'counted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
