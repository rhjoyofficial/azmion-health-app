<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Areas\AreaTree;
use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The profile fields of plan-WP-08 decision 5, each optional: name 1 to 100 (letters of any script, spaces, `.` `-` `'`),
 * birth date (web DD/MM/YYYY as typed, API YYYY-MM-DD), sex, any upazila that exists (outside coverage too, BR-14),
 * language, blood group or empty; `version` is the page's (decision 8). Which of them this reader may save is
 * UpdateProfile's question. `declaration` and `versions` are for a birth date that makes a dependant an adult (review
 * RW8A-SEC, M1). fieldRules() and fields() also serve the add-dependant form (decision 13).
 */
class ProfileRequest extends FormRequest
{
    use ProblemValidation;

    /** Letters and their marks of any script, the two joiners Bangla writing uses, spaces and . - '; a letter comes first. */
    public const string NAME = "/\\A\\p{L}[\\p{L}\\p{M}\\x{200C}\\x{200D} .\\-']*\\z/u";

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fieldRules('sometimes', $this->is('api/*')) + [
            'version' => ['sometimes', 'nullable', 'string', 'max:64'],
            'declaration' => ['sometimes', 'nullable', 'boolean'],
            'versions' => ['sometimes', 'nullable', 'array'],
            ...self::shownPeople('seen_by'),
            ShownLocale::FIELD => ShownLocale::withVersions(),
        ];
    }

    /** @return array<array-key, mixed> document key => the version the page showed */
    public function versions(): array
    {
        return $this->array('versions');
    }

    /** @return array<string, list<string>> the rows of a family whose names stood on the page (Support\FamilySight) */
    public static function shownPeople(string $field): array
    {
        return [$field => ['sometimes', 'nullable', 'array', 'list', 'max:50'], "{$field}.*" => ['uuid']];
    }

    /** @return list<string> */
    public function seenBy(): array
    {
        return array_values($this->array('seen_by'));
    }

    /** The `dependant_permission` declaration of decision 13; whether it is needed is the Action's question. */
    public function declared(): bool
    {
        return $this->boolean('declaration');
    }

    /** @return array<string, list<mixed>> the rules of the six profile fields; $presence is `sometimes` or `required` */
    public static function fieldRules(string $presence, bool $api): array
    {
        return [
            'name' => [$presence, 'required', 'string', 'min:1', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || preg_match(self::NAME, $value) !== 1) {
                    $fail(Words::get('accounts_errors.name_letters'));
                }
            }],
            'birth_date' => [$presence, 'required', 'string', $api ? 'date_format:Y-m-d' : 'date_format:d/m/Y'],
            'sex' => [$presence, 'required', 'string', 'in:female,male,other'],
            'upazila_id' => [$presence, 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || app(AreaTree::class)->findUpazila($value) === null) {
                    $fail('validation.exists')->translate();
                }
            }],
            'preferred_language' => [$presence, 'required', 'string', 'in:bn,en'],
            'blood_group' => ['sometimes', 'nullable', 'string', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        if (is_string($name)) {
            // A phone keyboard types a curly apostrophe; runs of blanks become one space.
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{2019}", "'", $name)))]);
        }
    }

    /** @return array<string, string|null> column => value of the fields that were sent; birth_date as Y-m-d */
    public function fields(): array
    {
        $fields = [];
        foreach (['name' => 'display_name', 'birth_date' => 'birth_date', 'sex' => 'sex', 'upazila_id' => 'upazila_id',
            'preferred_language' => 'preferred_language', 'blood_group' => 'blood_group'] as $input => $column) {
            if (! $this->has($input)) {
                continue;
            }
            $value = $this->input($input);
            $fields[$column] = is_string($value) && $value !== '' ? $value : null;
        }
        if (isset($fields['birth_date']) && ! $this->is('api/*')) {
            $fields['birth_date'] = (\DateTimeImmutable::createFromFormat('!d/m/Y', $fields['birth_date']) ?: null)?->format('Y-m-d');
        }

        return $fields;
    }
}
