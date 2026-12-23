<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Catalogue;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/departments and PATCH /admin/departments/{department} (with the row's version). */
final class SaveDepartmentRequest extends FormRequest
{
    use ProblemValidation;

    public const string NO_CONTROL = '/[\x00-\x1F\x7F]/u';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name_bn' => ['required', 'string', 'min:2', 'max:80', 'not_regex:'.self::NO_CONTROL],
            'name_en' => ['required', 'string', 'min:2', 'max:80', 'not_regex:'.self::NO_CONTROL],
            'sort' => ['required', 'integer', 'between:0,9999'],
            'is_active' => ['required', 'boolean'],
            'version' => [$this->isMethod('PATCH') ? 'required' : 'prohibited', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array{name_en: string, name_bn: string, sort: int, is_active: bool} */
    public function values(): array
    {
        return [
            'name_en' => $this->string('name_en')->trim()->value(),
            'name_bn' => $this->string('name_bn')->trim()->value(),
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
