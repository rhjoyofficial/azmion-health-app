<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Modules\Doctors\Enums\MemberRole;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** A supervisor adds a duty doctor and nobody else (plan-WP-11 decision 42). */
final class ConsoleMemberRequest extends FormRequest
{
    use ProblemValidation;

    /** Asked before the fields, so a shift the reader has no part in answers like one that does not exist. */
    public function authorize(): Response
    {
        return Gate::inspect('manageMembers', $this->route('shift'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'doctor_id' => ['required', 'uuid'],
            'role' => ['required', Rule::in([MemberRole::DutyDoctor->value])],
        ];
    }
}
