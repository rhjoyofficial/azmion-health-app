<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Support\PharmacyOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Medicines of a prescription for a pharmacy, with the yes in the same request. */
final class PharmacyRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_LINES = 60;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version_id' => ['bail', 'required', 'string', 'uuid'],
            'partner_id' => ['bail', 'required', 'string', 'uuid'],
            'item_ids' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.self::MOST_LINES],
            'item_ids.*' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
            'upazila_id' => ['bail', 'required', 'string', 'uuid'],
            'address' => ['bail', 'required', 'string', 'min:5', 'max:300'],
            'agree' => ['bail', 'required', 'accepted'],
            'text_version' => ['bail', 'required', 'integer', 'min:1'],
            'text_locale' => ['bail', 'required', 'string', Rule::in(['bn', 'en'])],
            'form_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function order(): PharmacyOrder
    {
        return new PharmacyOrder(
            versionId: strtolower($this->string('version_id')->toString()),
            partnerId: strtolower($this->string('partner_id')->toString()),
            itemIds: array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), (array) $this->input('item_ids'))),
            upazilaId: strtolower($this->string('upazila_id')->toString()),
            address: $this->string('address')->trim()->toString(),
            textVersion: $this->integer('text_version'),
            shownLocale: $this->string('text_locale')->toString(),
            formId: is_string($this->input('form_id')) ? strtolower($this->input('form_id')) : null,
        );
    }
}
