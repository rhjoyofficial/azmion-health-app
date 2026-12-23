<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** POST /admin/doctors/{doctor}/bmdc: the number as it stands in the register, with the version of the page. */
final class CorrectBmdcRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'bmdc_number' => ['required', 'string', 'max:40'],
            'reason' => self::REASON,
        ];
    }
}
