<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Perks\Http\Support\PerkOffice;
use App\Modules\Perks\Support\CouponWords;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new discount code. It always has a number of uses, and a percent code a largest sum: so everybody sees what it can cost. */
final class SaveCouponRequest extends FormRequest
{
    use ProblemValidation;

    public const int MOST_USES = 1000000;

    public const int MOST_TAKA = 100000;

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $this->merge(['code' => is_string($code) && trim($code) !== '' ? mb_strtoupper(trim($code)) : null]);
    }

    /** @return array<string, mixed> */
    public function rules(Clock $clock): array
    {
        $taka = ['bail', 'nullable', 'integer', 'between:1,'.self::MOST_TAKA];

        return [
            'code' => ['bail', 'nullable', 'string', 'regex:'.CouponWords::PATTERN],
            'kind' => ['bail', 'required', Rule::in(['fixed', 'percent'])],
            'value_taka' => [...$taka, 'required_if:kind,fixed'],
            'value_bp' => ['bail', 'nullable', 'required_if:kind,percent', 'integer', 'between:1,10000'],
            'max_discount_taka' => [...$taka, 'required_if:kind,percent'],
            'min_spend_taka' => ['bail', 'required', 'integer', 'between:0,'.self::MOST_TAKA],
            'applies_to' => ['bail', 'required', 'array', 'list', 'min:1'],
            'applies_to.*' => ['distinct', Rule::in(PerkOffice::PURPOSES)],
            'valid_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'valid_to' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:valid_from', 'after_or_equal:'.DhakaTime::date($clock->now())],
            'max_uses' => ['bail', 'required', 'integer', 'between:1,'.self::MOST_USES],
            'max_uses_per_user' => ['bail', 'required', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, mixed> the row, without what the other kind of discount needs */
    public function terms(): array
    {
        $isFixed = $this->input('kind') === 'fixed';

        return [
            'code' => $this->input('code'), 'kind' => $isFixed ? 'fixed' : 'percent',
            'value_taka' => $isFixed ? $this->integer('value_taka') : null,
            'value_bp' => $isFixed ? null : $this->integer('value_bp'),
            'max_discount_taka' => $isFixed ? null : $this->integer('max_discount_taka'),
            'min_spend_taka' => $this->integer('min_spend_taka'), 'applies_to' => $this->array('applies_to'),
            'valid_from' => DhakaTime::dayStart($this->string('valid_from')->value()), 'valid_to' => DhakaTime::dayEnd($this->string('valid_to')->value()),
            'max_uses' => $this->integer('max_uses'), 'max_uses_per_user' => $this->integer('max_uses_per_user'),
        ];
    }
}
