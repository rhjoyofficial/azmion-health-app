<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DigitStyle;
use Illuminate\Foundation\Http\FormRequest;

/** Accepting an invitation (plan-WP-08 decision 14): six digits, Latin or Bangla, and the ticks of the kind that has a text. */
final class AcceptInvitationRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'digits:6'],
            'ticks' => ['sometimes', 'nullable', 'array'],
            'versions' => ['sometimes', 'nullable', 'array'],
            ShownLocale::FIELD => ShownLocale::withVersions(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => trim(DigitStyle::Latin->apply($code))]);
        }
    }

    public function code(): string
    {
        return (string) $this->input('code');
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
}
