<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Core\Http\ProblemValidation;

/** The tap on "sign": the hash of the words the preview showed, and why a point of the checklist is open. */
final class SignRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['wordsHash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'], 'closeReason' => ['nullable', 'string', 'max:500']];
    }

    public function wordsHash(): string
    {
        return $this->string('wordsHash')->toString();
    }

    public function closeReason(): ?string
    {
        return $this->filled('closeReason') ? trim($this->string('closeReason')->toString()) : null;
    }
}
