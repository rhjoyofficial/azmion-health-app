<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

/** The PIN before a draft is deleted; VerifyPin says whether it is the right one. */
final class WithdrawRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['pin' => ['required', 'string', 'max:12']];
    }

    public function pin(): string
    {
        return (string) $this->validated('pin');
    }
}
