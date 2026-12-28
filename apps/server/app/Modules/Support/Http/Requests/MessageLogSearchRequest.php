<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The search of the message log: one whole number, in the body only. */
final class MessageLogSearchRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['phone' => ['bail', 'required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || BdPhone::tryParse($value) === null) {
                $fail(Words::get('auth_errors.phone_invalid'));
            }
        }]];
    }

    public function phone(): string
    {
        return BdPhone::parse((string) $this->validated('phone'));
    }
}
