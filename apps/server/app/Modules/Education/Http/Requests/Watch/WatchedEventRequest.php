<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Watch;

/** What the app says about a film that played: only that it ran to the end. The start is counted where the addresses are given. */
final class WatchedEventRequest extends WatchedVersionRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['event' => ['required', 'string', 'in:complete'], ...parent::rules()];
    }
}
