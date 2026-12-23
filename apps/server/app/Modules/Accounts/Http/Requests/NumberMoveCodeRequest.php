<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/phone-change-requests/code { phone } and /verify { phone, code } (plan-WP-08 decision 37). There is no
 * purpose field: one that is sent is not read.
 */
final class NumberMoveCodeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32'],
            ...($this->routeIs('*.verify') ? ['code' => ['required', 'string', 'regex:/^\d{6}$/']] : []),
        ];
    }
}
