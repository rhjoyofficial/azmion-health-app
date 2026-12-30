<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The new account of a doctor who has left, and how it was made sure that it is the doctor who asks. */
final class LeftAccountRequest extends FormRequest
{
    use AccountInput;
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...$this->accountRules(), 'note' => ['bail', 'required', 'string', 'min:10', 'max:500']];
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
