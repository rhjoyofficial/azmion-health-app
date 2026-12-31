<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The code as somebody typed it: small letters and spaces are fine. */
final class RedeemInviteRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['invite_code' => ['required', 'string', 'max:40']];
    }

    public function code(): string
    {
        return (string) $this->validated('invite_code');
    }
}
