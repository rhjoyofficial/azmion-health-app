<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The second step typed on a screen (sign-in, step-up, turning two-step off): the PIN, an authenticator code or a
 * recovery code. Which one counts follows the enrolled method (R6, VerifySecondStep); the API's `ticket` is read by
 * RateLimits::currentTicket, never from a hidden field on the web.
 */
final class SecondStepRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pin' => ['required_without_all:code,recovery_code', 'nullable', 'string', 'max:12'],
            'code' => ['required_without_all:pin,recovery_code', 'nullable', 'string', 'regex:/^\d{6}$/'],
            'recovery_code' => ['required_without_all:pin,code', 'nullable', 'string', 'max:20'],
            'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    public function pin(): ?string
    {
        return is_string($this->input('pin')) ? $this->input('pin') : null;
    }

    public function code(): ?string
    {
        return is_string($this->input('code')) ? $this->input('code') : null;
    }

    public function recoveryCode(): ?string
    {
        return is_string($this->input('recovery_code')) ? $this->input('recovery_code') : null;
    }
}
