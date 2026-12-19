<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\RuleData;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST .../submit { changeNote? } and POST .../send-back { reason } (decision 12): a send-back needs the reviewer's
 * reason; a submit may replace the change note.
 */
final class RuleNoteRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'changeNote' => ['nullable', 'string', 'max:2000'],
            'reason' => [$this->routeIs('admin.rule-data.*.send-back') ? 'required' : 'nullable', 'string', 'max:500'],
        ];
    }

    public function changeNote(): ?string
    {
        $note = $this->validated('changeNote');

        return is_string($note) ? $note : null;
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
