<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A staff write that carries only its written reason (1 to 500 characters), kept on the audit row: lock, unlock, sign out. */
final class WrittenReasonRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
