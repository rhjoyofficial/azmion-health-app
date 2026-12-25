<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of the website: the answers by the id of their question, and the version the page showed. Only the frame is looked at
 * here. SaveIntake holds every answer to its question, so that no id a client made up stands in a message.
 */
final class IntakeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answers' => ['bail', 'present', 'array', 'max:50'],
            'version' => ['bail', 'sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<array-key, mixed> */
    public function answers(): array
    {
        return (array) $this->input('answers');
    }

    public function version(): ?string
    {
        $version = $this->input('version');

        return is_string($version) ? $version : null;
    }
}
