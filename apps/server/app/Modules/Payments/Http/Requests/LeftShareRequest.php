<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Who gets a share that nobody earned, and why. */
final class LeftShareRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to' => ['bail', 'required', 'string', Rule::in([LeftShare::TO_PATIENT, LeftShare::TO_DOCTOR])],
            'note' => ['bail', 'required', 'string', 'min:10', 'max:500'],
        ];
    }

    /** @return LeftShare::TO_* */
    public function to(): string
    {
        return $this->string('to')->value() === LeftShare::TO_DOCTOR ? LeftShare::TO_DOCTOR : LeftShare::TO_PATIENT;
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
