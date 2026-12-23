<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The two sign-up ticks with the versions and the language the page showed (WB-15, re-consent):
 * `{ticks: {key: bool}, versions: {key: int}, shownLocale: 'bn'|'en'}`.
 */
final class ConsentTicksRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ticks' => ['required', 'array:signup_required,signup_optional'],
            'ticks.*' => ['boolean'],
            'versions' => ['required', 'array:signup_required,signup_optional'],
            'versions.*' => ['integer', 'min:1'],
            ShownLocale::FIELD => ShownLocale::rules(),
            'ticket' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, bool> */
    public function ticks(): array
    {
        $ticks = $this->input('ticks');

        return is_array($ticks) ? array_map(fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_BOOL), $ticks) : [];
    }

    /** The language of the texts the page showed. */
    public function shownLocale(): string
    {
        return (string) $this->input(ShownLocale::FIELD);
    }

    /** @return array<string, int> */
    public function versions(): array
    {
        $versions = $this->input('versions');

        return is_array($versions) ? array_map(fn (mixed $v): int => (int) $v, $versions) : [];
    }
}
