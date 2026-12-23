<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Foundation\Http\FormRequest;

/** One health condition (plan-WP-08 decision 9): the text, an optional onset date (DD/MM/YYYY, not in the future), status. */
final class ConditionRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'condition' => ['required', 'string', 'min:1', 'max:500'],
            'onset_date' => ['sometimes', 'nullable', 'string', 'bail', 'date_format:d/m/Y', 'before_or_equal:'.DhakaTime::date(app(Clock::class)->now())],
            'status' => ['required', 'string', 'in:active,resolved,unknown'],
        ];
    }

    /** @return array{text_enc: string, onset_on: string|null, status: string} */
    public function row(): array
    {
        $typed = (string) $this->input('onset_date');

        return [
            'text_enc' => trim((string) $this->input('condition')),
            'onset_on' => $typed === '' ? null : (\DateTimeImmutable::createFromFormat('!d/m/Y', $typed) ?: null)?->format('Y-m-d'),
            'status' => (string) $this->input('status'),
        ];
    }
}
