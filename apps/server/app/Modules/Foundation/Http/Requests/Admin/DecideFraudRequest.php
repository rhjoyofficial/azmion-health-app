<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests\Admin;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** What a line of misuse is, and why (`fraud_signals_note_check` has the same ends). */
final class DecideFraudRequest extends FormRequest
{
    use ProblemValidation;

    public const int NOTE_MIN = 10;

    protected function prepareForValidation(): void
    {
        $note = $this->input('note');
        if (is_string($note)) {
            $this->merge(['note' => trim($note)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['as' => ['required', 'string', 'in:dismissed,confirmed'], 'note' => ['required', 'string', 'min:'.self::NOTE_MIN, 'max:500']];
    }

    /** @return 'dismissed'|'confirmed' */
    public function decision(): string
    {
        return $this->validated('as') === 'confirmed' ? 'confirmed' : 'dismissed';
    }
}
