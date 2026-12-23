<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** What an admin types to accept a deletion (AD-23, decision 33). AcceptDeletion compares it, under the locks. */
final class AcceptDeletionRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['typed' => ['required', 'string', 'max:20']];
    }

    public function typed(): string
    {
        return (string) $this->validated('typed');
    }
}
