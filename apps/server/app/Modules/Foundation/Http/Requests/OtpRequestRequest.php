<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /api/v1/auth/otp/request: the phone, the purpose (decision 6) and which app asks (patient or doctor). */
final class OtpRequestRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32'],
            'purpose' => ['sometimes', 'string', 'max:32'],
            'app' => ['sometimes', 'string', 'in:patient,doctor'],
            'locale' => ['sometimes', 'string', 'in:bn,en'],
            // A device that was signed in with this login before has a count of its own (plan-WP-15 decision 6).
            'trust_token' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
