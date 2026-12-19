<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /{s}/settings/pin and /api/v1/me/pin: the current PIN, the new one twice. */
final class ChangePinRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'current_pin' => ['required', 'string', 'max:12'],
            'pin' => ['required', 'string', 'max:12'],
            'pin_confirmation' => ['required', 'string', 'max:12'],
        ];
    }
}
