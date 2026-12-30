<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Models\User;
use App\Modules\Booking\Support\CancelBy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Leave the line": the share the page showed, so nobody gets less than they read, and where the money goes when that was asked. */
final class LeaveQueueRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'share_bp' => ['bail', 'present', 'nullable', 'integer', 'min:0', 'max:10000'],
            'refund_to' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(['original_method', 'wallet'])],
        ];
    }

    public function by(User $user): CancelBy
    {
        $to = $this->input('refund_to');

        return CancelBy::leave($user, $this->input('share_bp') === null ? null : $this->integer('share_bp'), is_string($to) ? $to : null);
    }
}
