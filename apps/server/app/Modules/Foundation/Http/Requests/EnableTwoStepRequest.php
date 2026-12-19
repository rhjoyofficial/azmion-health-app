<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Turning two-step on (decision 18): a fresh phone code and the PIN, or the authenticator code for a TOTP user (R6). */
final class EnableTwoStepRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'pin' => ['required_without:totp_code', 'nullable', 'string', 'max:12'],
            'totp_code' => ['required_without:pin', 'nullable', 'string', 'regex:/^\d{6}$/'],
        ];
    }
}
