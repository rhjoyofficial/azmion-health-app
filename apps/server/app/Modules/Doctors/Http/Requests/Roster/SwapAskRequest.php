<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Roster;

use App\Core\Http\ProblemValidation;
use App\Modules\Doctors\Enums\SwapKind;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** A doctor asks about the own seat (plan-WP-11 decision 45). */
final class SwapAskRequest extends FormRequest
{
    use ProblemValidation;

    /** Asked before the fields; a shift that has started is the Action's 409. */
    public function authorize(): Response
    {
        return Gate::inspect('viewOwn', $this->route('shift'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(SwapKind::class)],
            'to_doctor_id' => [Rule::requiredIf($this->input('kind') === SwapKind::Swap->value), 'nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function kind(): SwapKind
    {
        return SwapKind::from((string) $this->validated('kind'));
    }

    public function doctorId(): ?string
    {
        $id = $this->validated('to_doctor_id');

        return is_string($id) ? $id : null;
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
