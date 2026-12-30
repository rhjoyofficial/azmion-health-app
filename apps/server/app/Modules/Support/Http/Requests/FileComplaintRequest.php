<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new complaint (plan-WP-15 decision 26). Whether the visit is one of theirs is asked by the Action. */
final class FileComplaintRequest extends FormRequest
{
    /** As the database has them (015025). */
    public const array TOPICS = ['doctor_conduct', 'staff_conduct', 'prescription', 'no_show', 'payment', 'refund', 'technical', 'privacy', 'other'];

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'topic' => ['required', 'string', Rule::in(self::TOPICS)],
            'body' => ['required', 'string', 'max:'.WriteToSupportRequest::MOST_LETTERS],
            'clinical' => ['required', 'boolean'],
            'visit' => ['nullable', 'uuid'],
        ];
    }

    public function topic(): string
    {
        return (string) $this->validated('topic');
    }

    public function body(): string
    {
        return trim((string) $this->validated('body'));
    }

    public function isClinical(): bool
    {
        return $this->boolean('clinical');
    }

    public function visit(): ?string
    {
        $visit = $this->validated('visit');

        return is_string($visit) ? strtolower($visit) : null;
    }
}
