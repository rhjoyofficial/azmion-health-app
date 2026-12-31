<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use App\Modules\Support\Contracts\IncidentChoices;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One step of our own people in a complaint; which fields it takes is told by the last word of the address. */
final class DeskStepRequest extends FormRequest
{
    private const int MOST_NOTE = 2000;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return match ($this->segment(4)) {
            'notes' => ['note' => ['required', 'string', 'max:'.self::MOST_NOTE]],
            'escalate' => ['note' => ['required', 'string', 'min:'.app(IncidentChoices::class)->wordsMin(), 'max:'.self::MOST_NOTE],
                'kind' => ['required', 'string', Rule::in(app(IncidentChoices::class)->kinds())], 'severity' => ['required', 'string', Rule::in(app(IncidentChoices::class)->severities())]],
            'topic' => ['topic' => ['required', 'string', Rule::in(FileComplaintRequest::TOPICS)], 'about' => ['nullable', 'uuid']],
            'clinical' => ['clinical' => ['required', 'boolean']],
            'visit' => ['visit' => ['required', 'uuid']],
            'ask-doctor' => ['question' => ['required', 'string', 'max:'.self::MOST_NOTE], 'names_visit' => ['required', 'boolean']],
            default => throw new \LogicException('no step of a complaint'),
        };
    }

    public function text(string $field): string
    {
        return trim((string) $this->validated($field));
    }

    public function id(string $field): ?string
    {
        $id = $this->validated($field);

        return is_string($id) ? strtolower($id) : null;
    }
}
