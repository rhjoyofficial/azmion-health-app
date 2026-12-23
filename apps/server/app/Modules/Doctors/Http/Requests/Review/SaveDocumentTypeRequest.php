<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Modules\Doctors\Actions\Review\SaveDocumentType;
use App\Modules\Doctors\Models\DoctorDocumentType;
use Illuminate\Validation\Rule;

/** POST and PATCH /admin/doctor-document-types (plan-WP-11 decision 15): the whole row, and why. */
final class SaveDocumentTypeRequest extends ReviewRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name_bn' => ['required', 'string', 'min:2', 'max:80'],
            'name_en' => ['required', 'string', 'min:2', 'max:80'],
            'is_required' => ['required', 'boolean'],
            'required_when' => ['required', Rule::in([DoctorDocumentType::ALWAYS, DoctorDocumentType::NON_GP_SPECIALITY])],
            'accepts' => ['required', 'array', 'min:1'],
            'accepts.*' => ['distinct', Rule::in(SaveDocumentType::FORMATS)],
            'has_number' => ['required', 'boolean'],
            'has_expiry' => ['required', 'boolean'],
            'sort' => ['required', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['required', 'boolean'],
            'reason' => self::REASON,
        ];
    }
}
