<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Papers of the record and a note for the doctor (plan-WP-17 decision 39). Which papers can go says the share itself. */
final class ReportRequest extends FormRequest
{
    use ProblemValidation;

    public const int NOTE_MAX = 1000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['papers' => ['required', 'list', 'min:1', 'max:500'], 'papers.*' => ['required', 'string', 'uuid'], 'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX]];
    }

    /** @return list<string> */
    public function papers(): array
    {
        return array_values(array_filter((array) $this->validated('papers'), is_string(...)));
    }

    public function note(): ?string
    {
        $note = trim($this->string('note')->toString());

        return $note === '' ? null : $note;
    }
}
