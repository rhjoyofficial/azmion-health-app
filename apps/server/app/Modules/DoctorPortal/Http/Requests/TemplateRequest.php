<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\DoctorPortal\Support\NoteWords;
use App\Modules\Prescriptions\Support\DraftInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a doctor keeps as a template. There is no field for a patient, a diagnosis or an earlier paper of one: whatever else is sent is not
 * taken over (plan-WP-19 decision 10).
 */
final class TemplateRequest extends FormRequest
{
    use ProblemValidation;

    public const array KINDS = ['prescription', 'advice', 'test_set', 'note'];

    /** What belongs to each kind. */
    private const array PARTS = [
        'prescription' => ['lines', 'adviceBn', 'adviceEn', 'followUpAfterDays', 'tests'],
        'advice' => ['adviceBn', 'adviceEn', 'followUpAfterDays'],
        'test_set' => ['tests'],
        'note' => ['note'],
    ];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $kind = $this->input('kind');

        return [
            'kind' => ['required', Rule::in(self::KINDS)],
            'name' => ['required', 'string', 'max:80'],
            'replaces' => ['sometimes', 'boolean'],
            'adviceBn' => ['nullable', 'string', 'max:2000'],
            'adviceEn' => ['nullable', 'string', 'max:2000'],
            'followUpAfterDays' => ['nullable', 'integer', 'between:1,365'],
            ...($kind === 'prescription' ? DraftInput::lineRules() : []),
            ...($kind === 'prescription' || $kind === 'test_set' ? DraftInput::testRules() : []),
            ...($kind === 'prescription' ? ['lines' => ['required', 'array', 'min:1', 'max:'.DraftInput::MAX_LINES]] : []),
            ...($kind === 'test_set' ? ['tests' => ['required', 'array', 'min:1', 'max:20']] : []),
            ...($kind === 'advice' ? ['adviceBn' => ['required_without:adviceEn', 'nullable', 'string', 'max:2000']] : []),
            ...($kind === 'note' ? ['note' => ['required', 'array:'.implode(',', NoteWords::FIELDS)], 'note.*' => ['nullable', 'string', 'max:20000']] : []),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return DraftInput::names();
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        $body = $this->safe()->only(self::PARTS[$this->string('kind')->toString()]);
        if (isset($body['lines'])) {
            $body['lines'] = array_map(static function (array $line): array {
                unset($line['priorPaperId'], $line['priorPaperSeen']);

                return $line;
            }, DraftInput::lines((array) $body['lines']));
        }
        if (isset($body['followUpAfterDays'])) {
            $body['followUpAfterDays'] = (int) $body['followUpAfterDays'];
        }
        if (isset($body['note'])) {
            $body['note'] = NoteWords::of((array) $body['note'])->toArray();
        }

        return $body;
    }
}
