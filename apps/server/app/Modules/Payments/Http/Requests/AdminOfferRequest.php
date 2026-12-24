<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Support\FeeKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/doctors/{doctor}/fee-offers. The note is for the doctor, the reason for the audit log. */
final class AdminOfferRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(FeeKey::MODES)],
            'fee_taka' => ['required', 'integer'],
            'applies_from' => ['required', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:500'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->value() : null;
    }
}
