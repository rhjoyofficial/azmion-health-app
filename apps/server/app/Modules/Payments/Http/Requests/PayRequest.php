<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Http\Support\WishInput;
use Illuminate\Foundation\Http\FormRequest;

/** A tap on "pay": the sum the page showed, so that nobody pays another one than they saw. */
final class PayRequest extends FormRequest
{
    use ProblemValidation, WishInput;

    /** Above every sum we ask for; the column holds more. */
    private const int MOST_TAKA = 10_000_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'use_wallet' => ['bail', 'required', 'boolean'],
            'total' => ['bail', 'required', 'integer', 'min:0', 'max:'.self::MOST_TAKA],
            // "Pay instead" of somebody of the family who pays right now (N13).
            'instead' => ['bail', 'sometimes', 'boolean'],
            ...self::wishRules(),
        ];
    }

    public function useWallet(): bool
    {
        return $this->boolean('use_wallet');
    }

    public function totalTaka(): int
    {
        return $this->integer('total');
    }

    public function instead(): bool
    {
        return $this->boolean('instead');
    }
}
