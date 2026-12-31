<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A medicine of the list with the usual dose: three marks as the table keeps them, "1-0-1". */
final class FavouriteRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'medicineId' => ['required', 'uuid'],
            'marks' => ['nullable', 'string', 'regex:/\A\d{1,2}(\.[05])?-\d{1,2}(\.[05])?-\d{1,2}(\.[05])?\z/'],
            'food' => ['nullable', 'required_with:foodMinutes', Rule::in(['before_food', 'after_food', 'with_food', 'bedtime'])],
            'foodMinutes' => ['nullable', 'integer', 'between:1,240', Rule::prohibitedIf(! in_array($this->input('food'), ['before_food', 'after_food'], true))],
            'days' => ['nullable', 'integer', 'between:1,365'],
            'ownWords' => ['nullable', 'string', 'max:300'],
        ];
    }

    /** @return array{marks: string|null, food: string|null, foodMinutes: int|null, days: int|null, ownWords: string|null} */
    public function dose(): array
    {
        $given = $this->validated();
        $words = trim((string) ($given['ownWords'] ?? ''));

        return [
            'marks' => $given['marks'] ?? null, 'food' => $given['food'] ?? null,
            'foodMinutes' => isset($given['foodMinutes']) ? (int) $given['foodMinutes'] : null,
            'days' => isset($given['days']) ? (int) $given['days'] : null, 'ownWords' => $words === '' ? null : $words,
        ];
    }
}
