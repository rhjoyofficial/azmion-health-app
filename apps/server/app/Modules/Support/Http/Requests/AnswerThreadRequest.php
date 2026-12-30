<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Our answer, with the danger word that the page showed while it was written (SeeAlarm::stateOf()). */
final class AnswerThreadRequest extends FormRequest
{
    /** @return array<string, list<string|int>> */
    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:'.WriteToSupportRequest::MOST_LETTERS], 'urgent_at' => ['nullable', 'string', 'max:40']];
    }

    public function body(): string
    {
        return trim((string) $this->validated('body'));
    }

    public function shown(): ?string
    {
        $shown = $this->validated('urgent_at');

        return is_string($shown) ? $shown : null;
    }
}
