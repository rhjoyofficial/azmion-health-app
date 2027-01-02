<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Modules\Payments\Contracts\DiscountWish;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A code and "use my tokens", as the price step and the payment send them. How many tokens that is, only the server says.
 *
 * @phpstan-require-extends FormRequest
 */
trait WishInput
{
    /** Longer than every code of ours; such a text is no code and is not looked for. */
    private const int LONGEST_CODE = 64;

    /** @return array<string, mixed> */
    private static function wishRules(): array
    {
        return ['coupon' => ['bail', 'sometimes', 'nullable', 'string', 'max:'.self::LONGEST_CODE], 'use_tokens' => ['bail', 'sometimes', 'boolean']];
    }

    /** Whoever may not use codes and tokens asks for none. */
    public function wish(): DiscountWish
    {
        $wish = new DiscountWish($this->filled('coupon') ? $this->string('coupon')->value() : null, $this->boolean('use_tokens') ? DiscountWish::ALL : 0);
        abort_if(($wish->code !== null || $wish->tokenTaka > 0) && $this->user()?->can('perks.rewards.use') !== true, 403);

        return $wish;
    }
}
