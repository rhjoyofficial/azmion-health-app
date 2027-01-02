<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use App\Modules\Support\Support\ReviewReasons;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The reason of a decision about a review, from the lists of ReviewReasons (plan-WP-15 decision 36). Words are never sent back: nobody changes one. */
final class DecideReviewRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', Rule::in(match ($this->route()?->getActionMethod()) {
            'publishStars' => ReviewReasons::WORDS_LEFT_OUT,
            'refuse' => ReviewReasons::REFUSED,
            default => [...ReviewReasons::WORDS_LEFT_OUT, ...ReviewReasons::REFUSED],
        })]];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
