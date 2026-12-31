<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\DoctorPortal\Support\NoteWords;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use Illuminate\Foundation\Http\FormRequest;

/** The whole note of the page, with the version it knows. A correction needs a reason as well. */
final class NoteRequest extends FormRequest
{
    use ProblemValidation;

    /** Letters in one field: more than anybody types, and less than would hurt. */
    private const int MOST = 20_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['present', 'nullable', 'string', 'max:64'],
            ...array_fill_keys(NoteWords::FIELDS, ['present', 'nullable', 'string', 'max:'.self::MOST]),
            ...($this->routeIs('*.correct') ? ['reason' => ReasonRequest::rule()] : ['ai_draft_id' => ['sometimes', 'nullable', 'uuid']]),
        ];
    }

    /** @return array<string, mixed> */
    public function note(): array
    {
        return $this->safe()->only([...NoteWords::FIELDS, 'ai_draft_id']);
    }

    public function reason(): string
    {
        return trim($this->string('reason')->toString());
    }
}
