<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One step of our people with a message of the contact page; which fields it takes is told by the last word of the address. */
final class ContactStepRequest extends FormRequest
{
    private const int MOST_NOTE = 2000;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return match ($this->segment(5)) {
            'done', 'spam' => ['note' => ['required', 'string', 'max:'.self::MOST_NOTE]],
            // "About whom" is a question of its own, so it has to be answered, also with "nobody is named".
            'complaint' => [
                'topic' => ['required', 'string', Rule::in(FileComplaintRequest::TOPICS)],
                'clinical' => ['required', 'boolean'],
                'whom' => ['required', 'string', 'in:doctor,colleague,nobody'],
                'doctor' => ['exclude_unless:whom,doctor', 'required', 'uuid'],
                'about' => ['exclude_unless:whom,colleague', 'required', 'uuid'],
            ],
            default => throw new \LogicException('no step of a message'),
        };
    }

    public function note(): string
    {
        return trim((string) $this->validated('note'));
    }

    public function topic(): string
    {
        return (string) $this->validated('topic');
    }

    public function id(string $field): ?string
    {
        $id = $this->validated($field);

        return is_string($id) ? strtolower($id) : null;
    }
}
