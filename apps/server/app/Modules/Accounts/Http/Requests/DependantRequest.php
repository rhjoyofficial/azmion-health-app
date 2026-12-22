<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Support\Relationship;
use Illuminate\Validation\Rule;

/**
 * The add-dependant form (plan-WP-08 decision 13): the profile fields, all asked for, the relationship, the ticks with
 * the version of each text the page showed, and the declaration. What is ticked enough is AddDependant's question.
 */
final class DependantRequest extends ProfileRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fieldRules('bail', $this->is('api/*')) + [
            'relationship' => ['required', 'string', Rule::enum(Relationship::class)],
            'ticks' => ['required', 'array'],
            'versions' => ['required', 'array'],
            'declaration' => ['sometimes', 'nullable', 'boolean'],
            'family_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function relationship(): Relationship
    {
        return Relationship::from((string) $this->input('relationship'));
    }

    /** @return array<array-key, bool> */
    public function ticks(): array
    {
        return array_map(fn (mixed $tick): bool => filter_var($tick, FILTER_VALIDATE_BOOLEAN), $this->array('ticks'));
    }

    /** @return array<array-key, mixed> */
    public function versions(): array
    {
        return $this->array('versions');
    }

    public function declared(): bool
    {
        return $this->boolean('declaration');
    }
}
