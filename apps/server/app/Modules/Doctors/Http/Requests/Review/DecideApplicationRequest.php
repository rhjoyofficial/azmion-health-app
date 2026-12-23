<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Modules\Doctors\Actions\Review\DecideApplication;
use Illuminate\Validation\Rule;

/** POST /admin/doctor-applications/{doctor}/decision (plan-WP-11 decision 20): the decision, the ticks, a choice for each document. */
final class DecideApplicationRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(DecideApplication::DECISIONS)],
            'checklist' => ['present', 'array', 'max:50'],
            'checklist.*' => ['string', 'max:32'],
            'credentials' => ['present', 'array', 'max:60'],
            'credentials.*' => ['array:id,decision,issued_on,expires_on,note,reason'],
            'credentials.*.id' => ['required', 'uuid', 'distinct'],
            'credentials.*.decision' => ['required', Rule::in(['verified', 'rejected'])],
            'credentials.*.issued_on' => ['nullable', 'date_format:Y-m-d'],
            'credentials.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
            'credentials.*.note' => ['nullable', 'string', 'max:500'],
            'credentials.*.reason' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'required_unless:decision,approve', 'string', 'max:500'],
        ];
    }
}
