<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Gateway\PracticeButton;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A button on the practice bank page. */
final class PressRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['button' => ['bail', 'required', 'string', Rule::enum(PracticeButton::class)]];
    }

    public function button(): PracticeButton
    {
        return PracticeButton::from($this->string('button')->toString());
    }
}
