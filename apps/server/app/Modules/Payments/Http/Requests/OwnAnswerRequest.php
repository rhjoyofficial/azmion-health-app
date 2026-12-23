<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /console/fee-offers/{offer}/answer. The reason is the doctor's own words for the office. */
final class OwnAnswerRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', Rule::in(AnswerFeeOffer::ANSWERS)],
            'fee_taka' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function feeTaka(): ?int
    {
        return $this->filled('fee_taka') ? $this->integer('fee_taka') : null;
    }

    public function words(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->value() : null;
    }
}
