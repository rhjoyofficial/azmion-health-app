<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The bell of one medicine: on or off, and its times (plan-WP-17 decision 37). */
final class ReminderRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['isOn' => ['required', 'boolean'], 'times' => ['required', 'list', 'min:1', 'max:24'], 'times.*' => ['required', 'string', 'date_format:H:i', 'distinct']];
    }

    /** @return list<string> */
    public function times(): array
    {
        return array_values(array_map(static fn (mixed $time): string => is_string($time) ? $time : '', (array) $this->input('times')));
    }
}
