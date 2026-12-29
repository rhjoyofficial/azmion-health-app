<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** When we shall call; whether we are there at that time is asked by the Action (OpenHours). */
final class AskCallBackRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'at' => ['required', 'date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.v\Z'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function at(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('at'))->utc();
    }

    public function note(): ?string
    {
        $note = trim((string) $this->validated('note'));

        return $note === '' ? null : $note;
    }
}
