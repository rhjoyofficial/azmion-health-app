<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/staff-approvals/{staffApproval}/approve (security review finding on FIX-1): for a phone change, the full
 * new number the approver typed. Whether it is needed, readable and the number asked for is checked by
 * DecideStaffApproval, under the lock of the request.
 */
final class ApproveStaffApprovalRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:40'],
        ];
    }
}
