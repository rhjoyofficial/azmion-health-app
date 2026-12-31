<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Stars and, if they like, words (plan-WP-15 decision 35). Whose consult it is is asked by the Action. */
final class GiveReviewRequest extends FormRequest
{
    public const int MOST_LETTERS = 1000;

    /** @return array<string, list<string|int>> */
    public function rules(): array
    {
        return ['stars' => ['required', 'integer', 'between:1,5'], 'words' => ['nullable', 'string', 'max:'.self::MOST_LETTERS]];
    }

    public function stars(): int
    {
        return $this->integer('stars');
    }

    public function words(): ?string
    {
        $words = trim((string) $this->validated('words'));

        return $words === '' ? null : $words;
    }
}
