<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/phone-moves/{move}/check (plan-WP-08 decision 37): the note of the video call, kept on the request, and the reason, kept on the audit row. */
final class CheckNumberMoveRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:10', 'max:1000'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
