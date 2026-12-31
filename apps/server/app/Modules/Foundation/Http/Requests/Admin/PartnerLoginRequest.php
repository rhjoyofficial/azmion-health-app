<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A login for somebody at a partner (plan-WP-22 decision 13): the phone typed twice, the name, a reason. */
final class PartnerLoginRequest extends FormRequest
{
    use PhoneTypedTwice, ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:20'],
            'phoneAgain' => ['required', 'string', 'max:20'],
            'displayName' => ['required', 'string', 'min:2', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function text(string $field): string
    {
        return $this->string($field)->trim()->toString();
    }
}
