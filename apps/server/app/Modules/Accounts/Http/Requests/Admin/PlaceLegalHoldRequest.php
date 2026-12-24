<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/legal-holds (plan-WP-08 decision 34): exactly one of a person or a consult, and why. */
final class PlaceLegalHoldRequest extends FormRequest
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
            'person_id' => ['required_without:consult_id', 'prohibits:consult_id', 'string', 'uuid'],
            'consult_id' => ['required_without:person_id', 'string', 'uuid'],
            'reason' => ['required', 'string', 'min:'.PlaceLegalHold::REASON_MIN, 'max:1000'],
        ];
    }

    /** @return 'person'|'consult' */
    public function on(): string
    {
        return $this->filled('person_id') ? 'person' : 'consult';
    }

    public function subjectId(): string
    {
        return (string) $this->input($this->on().'_id');
    }
}
