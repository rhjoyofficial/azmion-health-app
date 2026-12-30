<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Paid in the bank by hand: what the bank calls it. */
final class PayoutPaidRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reference' => ['bail', 'required', 'string', 'min:3', 'max:100']];
    }

    public function reference(): string
    {
        return $this->string('reference')->trim()->value();
    }
}
