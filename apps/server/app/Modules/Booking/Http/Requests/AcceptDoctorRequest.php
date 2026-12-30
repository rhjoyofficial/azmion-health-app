<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Booking\Support\ShownConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Yes, I take the other doctor": how the difference is paid, the sum the page showed, and the tick under the text of the consent. */
class AcceptDoctorRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'offer_id' => ['bail', 'required', 'string', 'uuid'],
            'settle' => ['bail', 'required', 'string', Rule::in(['pay_now', 'due'])],
            'use_wallet' => ['bail', 'exclude_unless:settle,pay_now', 'required', 'boolean'],
            'total' => ['bail', 'exclude_unless:settle,pay_now', 'required', 'integer', 'min:0', 'max:10000000'],
            'instead' => ['bail', 'sometimes', 'boolean'],
            // Whoever may not say this yes sends none; AnswerPass knows who may.
            'consent' => ['bail', 'sometimes', 'accepted'],
            'version' => ['bail', 'required_with:consent', 'integer', 'min:1'],
            'shown_locale' => ['bail', 'required_with:consent', 'string', Rule::in(['bn', 'en'])],
        ];
    }

    public function offerId(): string
    {
        return $this->string('offer_id')->lower()->toString();
    }

    public function paysNow(): bool
    {
        return $this->input('settle') === 'pay_now';
    }

    public function shownConsent(): ?ShownConsent
    {
        return $this->boolean('consent') ? new ShownConsent($this->integer('version'), $this->string('shown_locale')->toString()) : null;
    }
}
