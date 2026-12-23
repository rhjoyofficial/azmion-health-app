<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/phone-moves/{move}/check (plan-WP-08 decision 37): the note of the video call and what the two calls gave (review RW8D2, H-3), kept on the request, and the reason, kept on the audit row. */
final class CheckNumberMoveRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // "Does not know" stops a normal move: nothing is checked, so no face and no note are asked for, and a note is dropped. On a
        // way back it stops nothing. The Action asks the same again, under its lock.
        $stops = $this->input('old_number_answer') === CheckSupportNumberMove::DOES_NOT_KNOW
            && ! PhoneChangeRequest::query()->whereKey(strtolower((string) $this->route('move')))->value('returns');

        return [
            'note' => $stops ? ['exclude'] : ['required', 'string', 'min:'.CheckSupportNumberMove::NOTE_MIN, 'max:500'],
            'reason' => ['required', 'string', 'max:500'],
            // The person on the new number was seen by video and the face matched the photo; no other answer checks a move.
            'face_matched' => $stops ? ['nullable', 'boolean'] : ['required', 'accepted'],
            'old_number_answer' => ['required', Rule::in(CheckSupportNumberMove::ANSWERS)],
        ];
    }
}
