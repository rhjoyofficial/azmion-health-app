<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Support\FeeKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/specialities/{speciality}/fees and /admin/doctors/{doctor}/fees (then with one of the doctor's specialities). */
final class SetFeeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'speciality_id' => [$this->route('doctor') === null ? 'prohibited' : 'required', 'uuid'],
            'booking_kind' => ['required', 'string', Rule::in(FeeKey::KINDS)],
            'mode' => ['required', 'string', Rule::in(FeeKey::MODES)],
            // Whole taka. The bounds are settings, asked by the Action (decision 28).
            'fee_taka' => ['required', 'integer'],
            'starts_on' => ['nullable', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function startsOn(): ?string
    {
        return $this->filled('starts_on') ? $this->string('starts_on')->value() : null;
    }
}
