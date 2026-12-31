<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\TokenEarnRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active rule for any purchase, 1 token per whole taka paid, valid from yesterday with no end.
 *
 * @extends Factory<TokenEarnRule>
 */
final class TokenEarnRuleFactory extends Factory
{
    /** @use AgreedByTwo<TokenEarnRule> */
    use AgreedByTwo;

    protected $model = TokenEarnRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Sample earn rule',
            'transaction_type' => 'any',
            'tokens_per_taka' => 1,
            'fixed_tokens' => null,
            'priority' => 100,
            'valid_from' => CarbonImmutable::now()->subDay(),
            'valid_to' => null,
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }
}
