<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Policies\DutyShiftPolicy;
use App\Modules\Doctors\Support\DoctorProblem;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The decision about a swap request, from AD-14 and from the console of the supervisor (plan-WP-11 decision 45). Staff give a
 * reason for a yes too, as for every change of the roster; a supervisor only for a no.
 */
final class SwapDecisionRequest extends FormRequest
{
    use ProblemValidation;

    public function authorize(): Response
    {
        $request = $this->route('request');
        if (! $request instanceof DutyShiftSwapRequest) {
            return Response::denyAsNotFound();
        }
        $shift = $this->route('shift');

        $answer = Gate::inspect('manageMembers', [$shift instanceof DutyShift ? $shift : $request->dutyShift, $request]);
        if ($answer->code() === DutyShiftPolicy::OWN_REQUEST) {
            // A page that is older than the request still has its button: say why, instead of a bare 403.
            throw new DoctorProblem(DutyShiftPolicy::OWN_REQUEST, 403);
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $user = $this->user();
        $isStaff = $user instanceof User && $user->account_kind === 'staff';

        return [
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'doctor_id' => ['nullable', 'uuid'],
            'reason' => [Rule::requiredIf($isStaff || $this->input('decision') === 'decline'), 'nullable', 'string', 'max:500'],
        ];
    }

    public function approves(): bool
    {
        return $this->validated('decision') === 'approve';
    }

    public function doctorId(): ?string
    {
        $id = $this->validated('doctor_id');

        return is_string($id) ? $id : null;
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
