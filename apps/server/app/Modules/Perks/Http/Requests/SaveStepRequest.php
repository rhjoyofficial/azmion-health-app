<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Perks\Http\Support\PerkOffice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new loyalty step, or a new tier of the shop. A change of names sends the two names and nothing else. */
final class SaveStepRequest extends FormRequest
{
    use ProblemValidation;

    /** What it gives. Without a largest sum the field comes empty. */
    public const array DISCOUNT = [
        'discount_bp' => ['bail', 'required', 'integer', 'between:1,10000'],
        'max_discount_taka' => ['bail', 'present', 'nullable', 'integer', 'between:1,'.SaveCouponRequest::MOST_TAKA],
    ];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $names = array_fill_keys(['name_en', 'name_bn'], ['bail', 'required', 'string', 'max:60']);
        if ($this->routeIs('admin.perks.steps.names')) {
            return $names;
        }

        return [
            ...$names, ...self::DISCOUNT,
            'key' => ['bail', 'required', 'string', 'regex:/^[a-z][a-z0-9_]{2,39}$/'],
            'applies_to' => ['bail', 'required', 'array', 'list', 'min:1'],
            'applies_to.*' => ['distinct', Rule::in(PerkOffice::PURPOSES)],
            ...($this->route('kind') === 'loyalty' ? [
                'measure' => ['bail', 'required', Rule::in(['spend_taka', 'paid_consults'])],
                'threshold' => ['bail', 'required', 'integer', 'between:1,100000000'],
            ] : []),
        ];
    }

    /** @return array{name_en: string, name_bn: string} */
    public function names(): array
    {
        return ['name_en' => $this->string('name_en')->trim()->value(), 'name_bn' => $this->string('name_bn')->trim()->value()];
    }

    /** @return array<string, mixed> */
    public function terms(): array
    {
        return [
            ...$this->names(), 'key' => $this->string('key')->value(), 'discount_bp' => $this->integer('discount_bp'),
            'max_discount_taka' => $this->filled('max_discount_taka') ? $this->integer('max_discount_taka') : null, 'applies_to' => $this->array('applies_to'),
            ...($this->route('kind') === 'loyalty' ? ['measure' => $this->string('measure')->value(), 'threshold' => $this->integer('threshold'), 'sort' => $this->integer('threshold')] : []),
        ];
    }
}
