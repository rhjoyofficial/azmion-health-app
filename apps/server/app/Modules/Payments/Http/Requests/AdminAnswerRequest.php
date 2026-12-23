<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/doctors/{doctor}/fee-offers/{offer}/answer. What an answer needs is asked by the Action. */
final class AdminAnswerRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', Rule::in(AnswerFeeOffer::ANSWERS)],
            'fee_taka' => ['nullable', 'integer'],
            'applies_from' => ['nullable', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function feeTaka(): ?int
    {
        return $this->filled('fee_taka') ? $this->integer('fee_taka') : null;
    }

    public function appliesFrom(): ?string
    {
        return $this->filled('applies_from') ? $this->string('applies_from')->value() : null;
    }
}
