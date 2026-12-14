<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /{s}/sign-in/code and /app/pin/forgot/code: a phone as typed, or `{resend: true}` for the number in the session. */
final class SendCodeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required_without:resend', 'nullable', 'string', 'max:32'],
            'resend' => ['sometimes', 'boolean'],
        ];
    }
}
