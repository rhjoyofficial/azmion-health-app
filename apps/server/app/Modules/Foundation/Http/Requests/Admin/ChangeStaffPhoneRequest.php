<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/staff/{user}/phone (plan-WP-09 decision 54): the new number typed twice, a reason, the approver for an admin. */
final class ChangeStaffPhoneRequest extends FormRequest
{
    use PhoneTypedTwice, ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:20'],
            'phoneAgain' => ['required', 'string', 'max:20'],
            'approverId' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
