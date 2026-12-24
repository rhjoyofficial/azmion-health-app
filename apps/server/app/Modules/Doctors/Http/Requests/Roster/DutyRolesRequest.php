<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The whole set the doctor holds afterwards, and the version of the set the page showed (plan-WP-11 decision 57). */
final class DutyRolesRequest extends FormRequest
{
    use ProblemValidation, ReadsReason;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array', 'max:2'],
            'roles.*' => ['string', Rule::in(SetDoctorDutyRoles::codes())],
            'expected' => ['required', 'string', 'max:80'],
            ...self::REASON,
        ];
    }
}
