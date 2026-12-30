<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The answer of the app: true with the text that was shown, or false. */
final class ApiReferralConsentRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isYes = fn (): bool => $this->boolean('consent');

        return [
            'consent' => ['bail', 'required', 'boolean'],
            'version' => ['bail', Rule::requiredIf($isYes), 'nullable', 'integer', 'min:1'],
            'shown_locale' => ['bail', Rule::requiredIf($isYes), 'nullable', 'string', Rule::in(['bn', 'en'])],
        ];
    }
}
