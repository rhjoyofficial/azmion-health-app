<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** One message, from either side: plain words, no file (plan-WP-15 decision 21). */
final class WriteToSupportRequest extends FormRequest
{
    public const int MOST_LETTERS = 2000;

    /** @return array<string, list<string|int>> */
    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:'.self::MOST_LETTERS]];
    }

    public function body(): string
    {
        return trim((string) $this->validated('body'));
    }
}
