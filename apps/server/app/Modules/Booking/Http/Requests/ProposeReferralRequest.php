<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Booking\Support\ReferralWish;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What the doctor asks for: exactly one of a doctor and a speciality. */
final class ProposeReferralRequest extends FormRequest
{
    use ProblemValidation;

    /** On the page of the consult its address says which consult it is, whatever is sent. */
    protected function prepareForValidation(): void
    {
        $consult = $this->route('consult');
        if (is_string($consult)) {
            $this->merge(['consult_id' => $consult]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consult_id' => ['bail', 'required', 'string', 'uuid'],
            'kind' => ['bail', 'required', 'string', Rule::in(['referral', 'second_opinion'])],
            'to_doctor_id' => ['bail', 'required_without:to_speciality_id', 'nullable', 'string', 'uuid'],
            'to_speciality_id' => ['bail', 'prohibits:to_doctor_id', 'nullable', 'string', 'uuid'],
            'reason' => ['bail', 'required', 'string', 'min:'.ReferralWish::REASON_MIN, 'max:'.ReferralWish::REASON_MAX],
        ];
    }

    public function wish(): ReferralWish
    {
        $id = fn (string $field): ?string => is_string($this->input($field)) ? strtolower($this->input($field)) : null;

        return new ReferralWish($this->string('consult_id')->lower()->toString(), $this->input('kind') === 'second_opinion' ? 'second_opinion' : 'referral',
            $id('to_doctor_id'), $id('to_speciality_id'), $this->string('reason')->toString());
    }
}
