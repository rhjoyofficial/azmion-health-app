<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use Illuminate\Validation\Rule;

/** POST /admin/doctors/{doctor}/credentials/{credential}/decision (plan-WP-11 decision 16; R9, H5: a note or a reason, never the other). */
final class DecideCredentialRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['verified', 'rejected'])],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ];
    }
}
