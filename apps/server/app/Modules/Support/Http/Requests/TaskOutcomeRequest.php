<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** What became of a task: reached or not, and always a word about it (plan-WP-15 decision 23). */
final class TaskOutcomeRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['reached' => ['required', 'boolean'], 'note' => ['required', 'string', 'max:500']];
    }

    public function isReached(): bool
    {
        return $this->boolean('reached');
    }

    public function note(): string
    {
        return trim((string) $this->validated('note'));
    }
}
