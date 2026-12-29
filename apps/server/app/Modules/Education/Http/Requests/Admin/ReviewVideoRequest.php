<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;
use App\Modules\Education\Models\HealthVideoReview;

/**
 * { decision, checks, note, person_shown, version }. "Approved" and "a person is shown who may not be shown" cannot both be true.
 * Which tick or note is missing says AnswerReview.
 */
final class ReviewVideoRequest extends VideoRequest
{
    protected const ?string ABILITY = 'decide';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:'.HealthVideoReview::APPROVED.','.HealthVideoReview::SENT_BACK],
            'checks' => ['nullable', 'array'],
            'note' => ['nullable', ...TextRules::lines(0, 500)],
            'person_shown' => ['required', 'boolean', 'declined_if:decision,'.HealthVideoReview::APPROVED],
        ];
    }

    public function isApproved(): bool
    {
        return $this->validated('decision') === HealthVideoReview::APPROVED;
    }

    /** @return array<array-key, mixed> */
    public function checks(): array
    {
        return (array) $this->validated('checks');
    }
}
