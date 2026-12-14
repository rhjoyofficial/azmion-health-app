<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Phone move start `{phone}` and confirm `{old_code, new_code}` (decision 38). */
final class PhoneMoveRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->routeIs('*.confirm')) {
            return [
                'old_code' => ['required', 'string', 'regex:/^\d{6}$/'],
                'new_code' => ['required', 'string', 'regex:/^\d{6}$/'],
                'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
            ];
        }

        return ['phone' => ['required', 'string', 'max:32']];
    }
}
