<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** One whole number (plan-WP-24 decision 21): no part of it, no name. */
final class LookUpRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || BdPhone::tryParse($value) === null) {
                $fail(Words::get('auth_errors.phone_invalid'));
            }
        }]];
    }

    /** E.164. */
    public function phone(): string
    {
        return BdPhone::parse((string) $this->input('phone'));
    }
}
