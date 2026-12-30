<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** How much a doctor wants to withdraw, in whole taka. Whether there is so much, the Action says. */
final class WithdrawRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['amount_taka' => ['bail', 'required', 'integer', 'min:1', 'max:100000000']];
    }

    public function taka(): int
    {
        return $this->integer('amount_taka');
    }
}
