<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Support\ConsentTexts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A consent text of AD-36 (plan-WP-08 decision 25): POST /admin/consent-texts makes a new version of a key we have, PUT
 * /admin/consent-texts/{doc} edits one language of a draft (its key comes from the row, never from the form). What a key
 * is for (audience, tick, required) is no input at all.
 */
final class ConsentTextRequest extends FormRequest
{
    use ProblemValidation;

    private const string NO_CONTROLS = 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...($this->isMethod('post') ? ['key' => ['required', 'string', 'max:64', Rule::exists('consent_documents', 'key')]] : []),
            'purposes' => ['required', 'array', 'list', 'min:1', 'max:'.count(ConsentTexts::PURPOSES)],
            'purposes.*' => ['string', 'distinct', Rule::in(ConsentTexts::PURPOSES)],
            'title' => ['required', 'string', 'max:200', self::NO_CONTROLS],
            'body' => ['required', 'string', 'max:50000', self::NO_CONTROLS],
            'reason' => ['required', 'string', 'max:300', self::NO_CONTROLS],
        ];
    }

    /** @return list<string> */
    public function purposes(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('purposes')));
    }

    public function text(string $field): string
    {
        return trim((string) $this->validated($field));
    }
}
