<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Two Mondays in Dhaka; the Action refuses another day and a week that is not ahead. */
final class CopyWeekRequest extends FormRequest
{
    use ProblemValidation, ReadsReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            ...self::REASON,
        ];
    }
}
