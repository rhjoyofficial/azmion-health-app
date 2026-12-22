<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The AD-09 search (plan-WP-08 decision 36): one exact Bangladesh mobile number and a written reason of 10 to 300
 * characters, in the body only. Never a name, never a part of a number.
 */
final class AccountSearchRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || BdPhone::tryParse($value) === null) {
                    $fail(Words::get('auth_errors.phone_invalid'));
                }
            }],
            'reason' => ['required', 'string', 'min:10', 'max:300'],
        ];
    }

    /** E.164. */
    public function phone(): string
    {
        return BdPhone::parse((string) $this->input('phone'));
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
