<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Support\DataRequests;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/data-requests: a request for a dependant removed past the restore window (plan-WP-08 decisions 35 and 49). */
final class OpenDataRequestRequest extends FormRequest
{
    use ProblemValidation;

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');
        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'person_id' => ['required', 'string', 'uuid'],
            'type' => ['required', 'string', Rule::in(DataRequests::TYPES)],
            'reason' => ['required', 'string', 'min:10', 'max:300'],
        ];
    }

    /** @return 'export'|'correction'|'deletion' */
    public function type(): string
    {
        /** @var 'export'|'correction'|'deletion' $type */
        $type = (string) $this->input('type');

        return $type;
    }
}
