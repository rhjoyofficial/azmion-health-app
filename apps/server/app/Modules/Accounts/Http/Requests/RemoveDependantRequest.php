<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Support\RemovalReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** An optional reason from the fixed list, kept in the audit row. */
final class RemoveDependantRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', Rule::enum(RemovalReason::class)]];
    }

    public function reason(): ?RemovalReason
    {
        return RemovalReason::tryFrom((string) $this->input('reason'));
    }
}
