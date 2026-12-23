<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The yes or no of the named colleague (plan-WP-11 decision 45). The colleague has no seat on the shift, so the shift of the
 * address is not one they can read: it is compared with the request and never opened for them.
 */
final class SwapAnswerRequest extends FormRequest
{
    use ProblemValidation;

    public function authorize(): Response
    {
        $request = $this->route('request');
        if (! $request instanceof DutyShiftSwapRequest || $request->duty_shift_id !== strtolower((string) $this->route('shift'))) {
            return Response::denyAsNotFound();
        }

        return Gate::inspect('answerSwap', [$request->dutyShift, $request]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['answer' => ['required', Rule::in(['accept', 'decline'])]];
    }

    public function accepts(): bool
    {
        return $this->validated('answer') === 'accept';
    }
}
