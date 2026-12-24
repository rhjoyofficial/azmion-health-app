<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use Illuminate\Validation\Rule;

/** PATCH /admin/doctors/{doctor}/status (plan-WP-11 decision 23): a step that is offered today, and why. */
final class SetDoctorStatusRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(SetDoctorStatus::OFFERED)],
            'reason' => self::REASON,
        ];
    }
}
