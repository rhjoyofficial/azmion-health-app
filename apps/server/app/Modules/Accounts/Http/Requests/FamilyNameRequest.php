<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use Illuminate\Foundation\Http\FormRequest;

/** The name of a family group, 1 to 60 (plan-WP-08 decision 11). */
final class FamilyNameRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:1', 'max:'.CreateFamilyGroup::NAME_MAX]];
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        if (is_string($name)) {
            $this->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $name))]);
        }
    }

    public function groupName(): string
    {
        return (string) $this->input('name');
    }
}
