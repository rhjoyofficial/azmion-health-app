<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** "I have the medicine" (plan-WP-17 decision 37). Which days are allowed says SayFirstDay. */
final class FirstDayRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['day' => ['required', 'string', 'date_format:Y-m-d']];
    }

    public function day(): string
    {
        return $this->string('day')->toString();
    }
}
