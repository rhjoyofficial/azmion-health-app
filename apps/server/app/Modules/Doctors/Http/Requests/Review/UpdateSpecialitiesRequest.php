<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** PUT /admin/doctors/{doctor}/specialities: the whole list and the primary one of it. How many is a setting, asked by the Action. */
final class UpdateSpecialitiesRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'specialities' => ['required', 'array', 'max:50'],
            'specialities.*' => ['uuid'],
            'primary' => ['required', 'uuid'],
            'reason' => self::REASON,
        ];
    }
}
