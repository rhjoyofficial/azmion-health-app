<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/content-questions: what one person writes down for another one to answer (plan-WP-17 decision 10). */
final class AskAboutContentRequest extends FormRequest
{
    use ProblemValidation;

    /** Kinds and what each needs, as the table of the questions holds it. */
    public const array KINDS = ['new_content', 'other_name', 'take_off', 'group_add', 'group_end'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $named = ['new_content', 'other_name'];
        $grouped = ['group_add', 'group_end'];

        return [
            'kind' => ['required', Rule::in(self::KINDS)],
            // English letters: the names of the law and of our list are compared in them.
            'name' => [Rule::requiredIf(fn (): bool => in_array($this->input('kind'), $named, true)), Rule::prohibitedIf(fn (): bool => ! in_array($this->input('kind'), $named, true)),
                'nullable', 'string', 'min:2', 'max:120', 'regex:/\A[\x20-\x7E]+\z/'],
            'ingredientId' => [Rule::requiredIf(fn (): bool => $this->input('kind') !== 'new_content'), Rule::prohibitedIf(fn (): bool => $this->input('kind') === 'new_content'),
                'nullable', 'uuid', Rule::exists('ingredients', 'id')],
            'group' => [Rule::requiredIf(fn (): bool => in_array($this->input('kind'), $grouped, true)), Rule::prohibitedIf(fn (): bool => ! in_array($this->input('kind'), $grouped, true)),
                'nullable', 'string', 'min:2', 'max:80', 'regex:/\A[\x20-\x7E]+\z/'],
            'source' => ['required', 'string', 'min:3', 'max:300'],
            'reason' => ReasonRequest::rule(),
        ];
    }

    /** @return 'new_content'|'other_name'|'take_off'|'group_add'|'group_end' */
    public function kind(): string
    {
        /** @var 'new_content'|'other_name'|'take_off'|'group_add'|'group_end' $kind one of KINDS, by the rules above */
        $kind = $this->string('kind')->toString();

        return $kind;
    }

    public function text(string $field): ?string
    {
        return $this->filled($field) ? trim($this->string($field)->toString()) : null;
    }
}
