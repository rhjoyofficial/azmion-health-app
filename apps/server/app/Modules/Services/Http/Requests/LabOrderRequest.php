<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Support\LabOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tests at a lab: where, which, when, and the sum the page showed. Whether all of it still holds is asked by PlaceLabOrder. */
final class LabOrderRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_TESTS = 20;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $home = Rule::requiredIf(fn (): bool => $this->input('kind') === LabOrder::HOME);

        return [
            'kind' => ['bail', 'required', 'string', Rule::in([LabOrder::HOME, LabOrder::WALK_IN])],
            'partner_id' => ['bail', 'required', 'string', 'uuid'],
            'service_ids' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.self::MOST_TESTS],
            'service_ids.*' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
            'total_taka' => ['bail', 'required', 'integer', 'min:0', 'max:20000000'],
            'upazila_id' => ['bail', $home, 'nullable', 'string', 'uuid'],
            'address' => ['bail', $home, 'nullable', 'string', 'min:5', 'max:300'],
            'day' => ['bail', $home, 'nullable', 'string', 'date_format:Y-m-d'],
            'window' => ['bail', $home, 'nullable', 'string', 'max:11'],
            'form_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
            'person_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function order(): LabOrder
    {
        $isHome = $this->input('kind') === LabOrder::HOME;

        return new LabOrder(
            kind: $isHome ? LabOrder::HOME : LabOrder::WALK_IN,
            partnerId: strtolower($this->string('partner_id')->toString()),
            serviceIds: array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), (array) $this->input('service_ids'))),
            shownTaka: $this->integer('total_taka'),
            upazilaId: $isHome ? strtolower($this->string('upazila_id')->toString()) : null,
            address: $isHome ? $this->string('address')->trim()->toString() : null,
            day: $isHome ? $this->string('day')->toString() : null,
            window: $isHome ? $this->string('window')->toString() : null,
            formId: is_string($this->input('form_id')) ? strtolower($this->input('form_id')) : null,
        );
    }
}
