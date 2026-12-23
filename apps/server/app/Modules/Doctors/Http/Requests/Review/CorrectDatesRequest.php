<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** PATCH /admin/doctors/{doctor}/credentials/{credential}/dates: a day left empty stays as it stands. */
final class CorrectDatesRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'reason' => self::REASON,
        ];
    }
}
