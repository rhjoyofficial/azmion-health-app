<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

final class PublishShiftRequest extends FormRequest
{
    use ProblemValidation, ReadsReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // `confirm`: the planner saw which free times go.
        return ['confirm' => ['required', 'boolean'], ...self::REASON];
    }
}
