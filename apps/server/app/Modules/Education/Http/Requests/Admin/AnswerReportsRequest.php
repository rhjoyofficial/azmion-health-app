<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Admin;

use App\Modules\Education\Http\Requests\TextRules;
use App\Modules\Education\Http\Requests\VideoRequest;
use Illuminate\Validation\Rule;

final class AnswerReportsRequest extends VideoRequest
{
    protected const ?string ABILITY = 'moderate';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', Rule::in(['dismissed', 'actioned'])],
            // The doctor reads it, as with "take off".
            'reason' => ['nullable', 'required_if:answer,actioned', ...TextRules::lines(5, 500)],
            'person_shown' => ['required', 'boolean', 'declined_if:answer,dismissed'],
        ];
    }

    /** Null: the reports are dismissed. */
    public function reason(): ?string
    {
        return $this->validated('answer') === 'actioned' ? $this->text('reason') : null;
    }
}
