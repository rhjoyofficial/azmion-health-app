<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A 6-digit phone code (web verify steps; the phone comes from the session). */
final class CodeRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'regex:/^\d{6}$/']];
    }
}
