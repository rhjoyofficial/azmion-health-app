<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** "I have read it": of the danger word that the page showed (SeeAlarm::stateOf()). Anything else is refused there, so nothing is said here. */
final class SeenRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['urgent_at' => ['nullable', 'string', 'max:40']];
    }

    public function shown(): ?string
    {
        $shown = $this->validated('urgent_at');

        return is_string($shown) ? $shown : null;
    }
}
