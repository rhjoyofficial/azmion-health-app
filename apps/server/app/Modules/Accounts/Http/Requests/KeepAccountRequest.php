<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The answer at the gate of a switched-off account (plan-WP-08 decision 51): `{choice: 'keep'|'delete'}`, and with "keep"
 * the required tick when the gate asked for it, as ConsentTicksRequest sends it. Whether it is needed is for KeepAccount.
 */
final class KeepAccountRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'choice' => ['required', 'string', 'in:keep,delete'],
            'ticks' => ['sometimes', 'nullable', 'array:signup_required'],
            'ticks.*' => ['boolean'],
            'versions' => ['sometimes', 'nullable', 'array:signup_required'],
            'versions.*' => ['integer', 'min:1'],
            ShownLocale::FIELD => ['sometimes', 'nullable', 'string', 'in:bn,en'],
            'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    public function keeps(): bool
    {
        return $this->validated('choice') === 'keep';
    }

    /** @return array<string, bool> */
    public function ticks(): array
    {
        $ticks = $this->input('ticks');

        return is_array($ticks) ? array_map(fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOL), $ticks) : [];
    }

    /** @return array<string, int> */
    public function versions(): array
    {
        $versions = $this->input('versions');

        return is_array($versions) ? array_map(fn (mixed $value): int => (int) $value, $versions) : [];
    }

    public function shownLocale(): string
    {
        $locale = $this->input(ShownLocale::FIELD);

        return is_string($locale) ? $locale : app()->getLocale();
    }
}
