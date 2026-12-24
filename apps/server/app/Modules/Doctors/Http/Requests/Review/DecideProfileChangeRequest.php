<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use Illuminate\Validation\Rule;

/** POST /admin/doctors/{doctor}/profile-change/decision (plan-WP-11 decision 47). */
final class DecideProfileChangeRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['accept', 'decline'])],
            'reason' => ['nullable', 'required_if:decision,decline', 'string', 'max:500'],
        ];
    }
}
