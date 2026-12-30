<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use Illuminate\Validation\Rule;

/** The answer of the app in one address (spec/05 M08): accept with the fields of the website, or decline. */
final class PassDecisionRequest extends AcceptDoctorRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $decision = ['decision' => ['bail', 'required', 'string', Rule::in(['accept', 'decline'])]];

        return $this->input('decision') === 'decline'
            ? [...$decision, 'offer_id' => ['bail', 'required', 'string', 'uuid']]
            : [...$decision, ...parent::rules()];
    }
}
