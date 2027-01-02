<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/contents/{ingredient}/forbid: never by telemedicine from now on, with where it stands. */
final class ForbidContentRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['source' => ['required', 'string', 'min:3', 'max:300'], 'reason' => ReasonRequest::rule()];
    }
}
