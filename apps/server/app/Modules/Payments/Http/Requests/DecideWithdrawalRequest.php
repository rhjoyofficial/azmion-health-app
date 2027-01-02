<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Yes or no to a withdrawal. A no carries the reason that the doctor reads. */
final class DecideWithdrawalRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['agrees' => ['required', 'boolean'], 'note' => ['bail', 'exclude_if:agrees,true', 'required', 'string', 'min:10', 'max:500']];
    }

    public function agrees(): bool
    {
        return $this->boolean('agrees');
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
