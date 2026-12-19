<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\RuleData;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST .../entries and PATCH .../entries/{entry}: { values } (decision 19). The cells themselves are checked by the
 * kind's handler inside RuleSetService, whose errors come back keyed `values.<column>`.
 */
final class RuleEntryRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'values' => ['required', 'array', 'max:20'],
        ];
    }

    /** @return array<string, mixed> */
    public function cells(): array
    {
        $values = $this->validated('values');

        return is_array($values) ? $values : [];
    }
}
