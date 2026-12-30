<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The number of the transfer, as the bank or bKash gives it. */
final class PaidItemRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reference' => ['bail', 'required', 'string', 'max:100']];
    }

    public function reference(): string
    {
        return $this->string('reference')->trim()->value();
    }
}
