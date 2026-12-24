<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A write of the fee desk that needs nothing but the reason: 1 to 500 characters, for the audit log. */
final class ReasonRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->value();
    }
}
