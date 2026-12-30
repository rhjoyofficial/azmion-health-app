<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Support\PartnerForm;
use Illuminate\Foundation\Http\FormRequest;

/** What the office writes about a partner, with the version of the row the page was given. */
final class PartnerRequest extends FormRequest
{
    use ProblemValidation;

    /** All upazilas of the country are fewer. */
    private const int MOST_AREAS = 700;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'upazila_id' => ['nullable', 'uuid'],
            'areas_served' => ['present', 'array', 'list', 'max:'.self::MOST_AREAS],
            'areas_served.*' => ['uuid', 'distinct:ignore_case'],
            // A lab may have a number with a wire: this is for the office and never dialled by a machine.
            'phone' => ['nullable', 'string', 'regex:/^[0-9+ ()-]{5,25}$/'],
            'address' => ['nullable', 'string', 'max:300'],
            'version' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function form(): PartnerForm
    {
        return new PartnerForm(
            $this->string('name')->trim()->toString(),
            $this->filled('upazila_id') ? $this->string('upazila_id')->lower()->toString() : null,
            array_values(array_map(strtolower(...), (array) $this->validated('areas_served'))),
            $this->filled('phone') ? $this->string('phone')->trim()->toString() : null,
            $this->filled('address') ? $this->string('address')->trim()->toString() : null,
        );
    }
}
