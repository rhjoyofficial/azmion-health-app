<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;

use Illuminate\Validation\Rule;

/** PATCH /admin/doctors/{doctor}/identity (plan-WP-11 decisions 12 and 47). */
final class UpdateIdentityRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'title' => ['nullable', 'string', 'max:80'],
            'sex' => ['required', Rule::in(UpdateDoctorIdentity::SEXES)],
            'qualifications' => ['present', 'array', 'max:'.UpdateDoctorIdentity::MAX_DEGREES],
            'qualifications.*' => ['array:degree,institute,year'],
            'qualifications.*.degree' => ['required', 'string', 'max:120'],
            'qualifications.*.institute' => ['nullable', 'string', 'max:160'],
            'qualifications.*.year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'reason' => self::REASON,
        ];
    }
}
