<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The two practice buttons (plan-WP-12 decision 23). */
final class PracticePayRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['practice' => ['bail', 'required', 'string', Rule::in(['paid', 'failed'])]];
    }

    public function paid(): bool
    {
        return $this->input('practice') === 'paid';
    }
}
