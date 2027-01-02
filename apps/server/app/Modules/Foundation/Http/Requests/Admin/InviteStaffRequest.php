<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use App\Modules\Foundation\Support\NewStaffAccount;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/staff (plan-WP-09 decision 36): phone typed twice, work name, title, contact email, roles, a reason. */
final class InviteStaffRequest extends FormRequest
{
    use PhoneTypedTwice, ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:20'],
            'phoneAgain' => ['required', 'string', 'max:20'],
            'displayName' => ['required', 'string', 'min:2', 'max:80'],
            'title' => ['nullable', 'string', 'max:80'],
            'email' => NewStaffAccount::EMAIL_RULES,
            'roles' => ['required', 'array', 'min:1', 'max:30'],
            'roles.*' => ['string', 'max:16'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
