<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** What a patient said on the phone about their money. */
final class AskForPayerRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['bail', 'required', 'string', 'max:500']];
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->value();
    }
}
