<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** One line of the price list of a lab. The code stands only on a new line: it never changes. */
final class PriceRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_TAKA = 1_000_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isNew = $this->route('line') === null;

        return [
            'code' => $isNew ? ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{0,31}$/'] : ['missing'],
            'name_en' => ['required', 'string', 'min:2', 'max:120'],
            'name_bn' => ['required', 'string', 'min:2', 'max:120'],
            'price_taka' => ['required', 'integer', 'min:1', 'max:'.self::MOST_TAKA],
            'is_active' => $isNew ? ['missing'] : ['required', 'boolean'],
            'version' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function text(string $field): string
    {
        return $this->string($field)->trim()->toString();
    }
}
