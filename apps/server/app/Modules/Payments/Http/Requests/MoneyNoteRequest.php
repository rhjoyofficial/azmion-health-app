<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** A decision of finance and why: 10 to 500 letters, for the log and for the second person. */
final class MoneyNoteRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['note' => ['bail', 'required', 'string', 'min:10', 'max:500']];
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
