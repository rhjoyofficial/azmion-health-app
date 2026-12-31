<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/data-requests/{req} (plan-WP-08 decision 35), one of three things: `assign` = `me`; `retry_export` = true;
 * or a next `status` with a note, an outcome and, for a correction, the corrected profile fields with the version of the
 * person they were typed on. Which step is open, and whether an outcome is needed, is TransitionDataRequest's question.
 */
final class WorkDataRequestRequest extends FormRequest
{
    use ProblemValidation;

    /** Form field => column of the fields operations may fix; the area is not among them. */
    private const array FIELDS = [
        'name' => 'display_name', 'birth_date' => 'birth_date', 'sex' => 'sex', 'preferred_language' => 'preferred_language', 'blood_group' => 'blood_group',
    ];

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        if (is_string($name)) {
            // As ProfileRequest reads a name: a curly apostrophe becomes ', runs of blanks one space.
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{2019}", "'", $name)))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $fields = array_intersect_key(ProfileRequest::fieldRules('sometimes', true), self::FIELDS);
        // The form shows what is stored, and that may be a sex or a birth date nobody has given yet.
        $fields['sex'] = ['sometimes', 'required', 'string', 'in:female,male,other,unknown'];
        $fields['birth_date'] = ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'];

        return [
            'assign' => ['sometimes', 'string', 'in:me'],
            'retry_export' => ['sometimes', 'accepted'],
            'doctor_of' => ['sometimes', 'required', 'string', 'max:40'],
            'status' => ['required_without_all:assign,retry_export,doctor_of', 'string', 'in:'.implode(',', TransitionDataRequest::statuses())],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'version' => ['sometimes', 'nullable', 'string', 'max:64'],
            ...$fields,
        ];
    }

    public function text(string $field): ?string
    {
        $text = trim((string) $this->input($field));

        return $text === '' ? null : $text;
    }

    /** @return array<string, string|null> column => value of the fields that were sent */
    public function fields(): array
    {
        $fields = [];
        foreach (self::FIELDS as $input => $column) {
            if ($this->has($input)) {
                $value = $this->input($input);
                $fields[$column] = is_string($value) && $value !== '' ? $value : null;
            }
        }

        return $fields;
    }
}
