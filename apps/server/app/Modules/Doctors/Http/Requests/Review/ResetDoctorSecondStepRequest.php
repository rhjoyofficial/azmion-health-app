<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

final class ResetDoctorSecondStepRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => self::REASON];
    }
}
