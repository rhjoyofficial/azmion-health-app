<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Enrol gate (`{method: 'pin'}` or `{method: 'totp'[, code]}`) and the switch back to the PIN (`{method: 'pin', code}`). */
final class EnrolRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', 'in:pin,totp'],
            'code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{6}$/'],
            'recovery_code' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
