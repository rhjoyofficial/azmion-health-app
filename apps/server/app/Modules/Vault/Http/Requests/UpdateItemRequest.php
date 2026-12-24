<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A change of a paper (plan-WP-18 decision 18): the page sends all three fields, the app only what changes. */
final class UpdateItemRequest extends FormRequest
{
    use PaperFields, ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_map(fn (array $rules): array => ['sometimes', ...$rules], $this->paperRules());
    }

    /** @return array{title?: string, kind?: string, occurred_on?: string} */
    public function changes(): array
    {
        $changes = [];
        foreach (['title', 'kind', 'occurred_on'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->string($field)->toString();
            }
        }

        return $changes;
    }
}
