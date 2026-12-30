<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Booking\Support\InstantOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What a page sends to join the line of "a doctor now". No kind, no doctor, no priority: the server knows them. */
final class JoinQueueRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'mode' => ['bail', 'required', 'string', Rule::in(['video', 'audio'])],
            'fee_shown_taka' => ['bail', 'required', 'integer', 'min:0', 'max:1000000'],
            'danger_check_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
            // "A sign was ticked, and I want to talk to a doctor of yours." JoinQueue asks the stored check whether that is so.
            'urgent' => ['bail', 'sometimes', 'boolean'],
            // The app alone sends it; the website names the person in the address.
            'person_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function order(): InstantOrder
    {
        $check = $this->input('danger_check_id');

        return new InstantOrder($this->input('mode') === 'audio' ? 'audio' : 'video', $this->integer('fee_shown_taka'), is_string($check) ? strtolower($check) : null, $this->boolean('urgent'));
    }

    /** For whom the app asks; null for the own person. */
    public function personId(): ?string
    {
        $id = $this->input('person_id');

        return is_string($id) ? strtolower($id) : null;
    }
}
