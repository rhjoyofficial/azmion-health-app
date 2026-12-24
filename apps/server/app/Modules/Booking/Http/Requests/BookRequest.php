<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Booking\Support\TimeOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a page sends to hold a time: the slot, the type, the price it showed and the danger check. It sells a normal consult and
 * nothing else: a `kind` that is sent all the same must say so, and every other word is refused (plan-WP-12 decision 19).
 */
final class BookRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'slot_id' => ['bail', 'required', 'string', 'uuid'],
            'mode' => ['bail', 'required', 'string', Rule::in(['video', 'audio'])],
            'fee_shown_taka' => ['bail', 'required', 'integer', 'min:0', 'max:1000000'],
            'danger_check_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
            'kind' => ['bail', 'sometimes', 'string', Rule::in(['scheduled'])],
            'person_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function order(): TimeOrder
    {
        $check = $this->input('danger_check_id');

        return new TimeOrder(
            strtolower($this->string('slot_id')->toString()),
            $this->input('mode') === 'audio' ? 'audio' : 'video',
            $this->integer('fee_shown_taka'),
            is_string($check) ? strtolower($check) : null,
        );
    }

    /** Whom the app books for; null for the own person. The website names the person in the address. */
    public function personId(): ?string
    {
        $id = $this->input('person_id');

        return is_string($id) ? strtolower($id) : null;
    }
}
