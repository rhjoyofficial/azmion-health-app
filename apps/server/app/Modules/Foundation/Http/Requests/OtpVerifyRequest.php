<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /api/v1/auth/otp/verify and /auth/staff/otp/verify: phone, code, purpose, the device's trust token if any. */
final class OtpVerifyRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'purpose' => ['sometimes', 'string', 'in:sign_in,sign_up,pin_reset,staff_sign_in'],
            'trust_token' => ['sometimes', 'nullable', 'string', 'max:64'],
            'platform' => ['sometimes', 'string', 'in:android,ios'],
        ];
    }
}
