<?php

declare(strict_types=1);

namespace App\Modules\Perks\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Perks\TokenEarnRuleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * How many tokens a payment earns (spec/02 token_earn_rules, FR-PAY-12, CR-09): tokens per whole taka paid or a fixed
 * number, never both. A lot pins its rule, so the terms never change after insert (plan-WP-05 R13): only name,
 * priority, valid_to and is_active do; a new term is a new rule. doctor_id, speciality_id and partner_service_id
 * point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $name
 * @property string|null $booking_kind
 * @property string|null $mode
 * @property string|null $doctor_id
 * @property string|null $speciality_id
 * @property int|null $min_amount_taka
 * @property int|null $max_amount_taka
 * @property int|null $tokens_per_taka
 * @property int|null $fixed_tokens
 * @property int $priority
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property bool $is_active
 */
#[UseFactory(TokenEarnRuleFactory::class)]
final class TokenEarnRule extends Model
{
    /** @use HasFactory<TokenEarnRuleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'token_earn_rules';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'min_amount_taka' => 'integer',
            'max_amount_taka' => 'integer',
            'tokens_per_taka' => 'integer',
            'fixed_tokens' => 'integer',
            'priority' => 'integer',
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<TokenLot, $this> */
    public function lots(): HasMany
    {
        return $this->hasMany(TokenLot::class, 'earn_rule_id');
    }
}
