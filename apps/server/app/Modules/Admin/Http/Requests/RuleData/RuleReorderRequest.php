<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\RuleData;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST .../entries/reorder: { ids } every entry id of the draft in the new order (decision 19). */
final class RuleReorderRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'max:5000'],
            'ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function ids(): array
    {
        $ids = $this->validated('ids');

        return is_array($ids) ? array_values(array_map(fn (mixed $id): string => strtolower((string) $id), $ids)) : [];
    }
}
