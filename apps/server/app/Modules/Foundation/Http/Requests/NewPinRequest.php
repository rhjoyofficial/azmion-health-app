<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A new PIN typed twice (set-PIN gate, forgot PIN, API PIN reset); its rules (6 digits, not easy) are PinPolicy's. */
final class NewPinRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pin' => ['required', 'string', 'max:12'],
            'pin_confirmation' => ['required', 'string', 'max:12'],
            'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
