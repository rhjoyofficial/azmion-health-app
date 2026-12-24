<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** What is no mobile number at all the Action refuses. */
final class FindDoctorRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'max:40'], 'reason' => self::REASON];
    }
}
