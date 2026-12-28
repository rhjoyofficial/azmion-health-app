<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `{ ids: [...] }` or `{ all: true }`, never both. `up_to` belongs to `all`: the moment the page was made, so that a notice that came
 * after it stays unread.
 */
final class ReadNoticesRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'ids' => ['required_without:all', 'prohibits:all', 'array', 'list', 'min:1', 'max:100'],
            'ids.*' => ['uuid'],
            'all' => ['sometimes', 'accepted'],
            'up_to' => ['nullable', 'prohibits:ids', 'date_format:Y-m-d\TH:i:s.u\Z'],
        ];
    }

    /** @return list<string>|null null: all of them */
    public function ids(): ?array
    {
        /** @var list<string>|null */
        return $this->validated('ids');
    }

    public function upTo(): ?CarbonImmutable
    {
        $given = $this->validated('up_to');

        return is_string($given) ? CarbonImmutable::parse($given) : null;
    }
}
