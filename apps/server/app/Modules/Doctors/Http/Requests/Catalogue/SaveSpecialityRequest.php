<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Catalogue;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/specialities and PATCH /admin/specialities/{speciality} (with the row's version). The slug is never taken. */
final class SaveSpecialityRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name_bn' => ['required', 'string', 'min:2', 'max:80', 'not_regex:'.SaveDepartmentRequest::NO_CONTROL],
            'name_en' => ['required', 'string', 'min:2', 'max:80', 'not_regex:'.SaveDepartmentRequest::NO_CONTROL],
            'department_id' => ['required', 'uuid'],
            'is_gp' => ['required', 'boolean'],
            'sort' => ['required', 'integer', 'between:0,9999'],
            'is_active' => ['required', 'boolean'],
            'version' => [$this->isMethod('PATCH') ? 'required' : 'prohibited', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array{name_en: string, name_bn: string, department_id: string, is_gp: bool, sort: int, is_active: bool} */
    public function values(): array
    {
        return [
            'name_en' => $this->string('name_en')->trim()->value(),
            'name_bn' => $this->string('name_bn')->trim()->value(),
            'department_id' => $this->string('department_id')->lower()->value(),
            'is_gp' => $this->boolean('is_gp'),
            'sort' => $this->integer('sort'),
            'is_active' => $this->boolean('is_active'),
        ];
    }

    public function reason(): ?string
    {
        return $this->has('reason') ? $this->string('reason')->trim()->value() : null;
    }

    public function version(): string
    {
        return $this->string('version')->value();
    }
}
