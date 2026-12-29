<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The tick before paying: which version of the text the page showed, and in which language. */
final class ConsultConsentRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consent' => ['bail', 'required', 'accepted'],
            'version' => ['bail', 'required', 'integer', 'min:1'],
            'shown_locale' => ['bail', 'required', 'string', Rule::in(['bn', 'en'])],
        ];
    }
}
