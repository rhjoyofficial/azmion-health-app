<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

/** PUT /admin/doctor-applications/{doctor}/retention (plan-WP-11 decision 11): one day or both, and why. */
final class SetRetentionRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reapply_allowed_from' => ['nullable', 'date_format:Y-m-d'],
            'erase_after' => ['nullable', 'date_format:Y-m-d'],
            'reason' => self::REASON,
        ];
    }
}
