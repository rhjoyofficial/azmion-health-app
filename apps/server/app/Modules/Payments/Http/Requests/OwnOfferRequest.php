<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Support\FeeKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /console/fee-offers. The server takes the primary speciality and the kind of consult. */
final class OwnOfferRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(FeeKey::MODES)],
            'fee_taka' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->value() : null;
    }
}
