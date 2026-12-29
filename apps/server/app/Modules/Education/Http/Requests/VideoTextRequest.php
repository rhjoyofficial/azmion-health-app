<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

/** The text of a new or a changed video (types/console-videos.d.ts: VideoText, with snake_case keys). */
final class VideoTextRequest extends ChangeVideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', ...TextRules::line(3, 120)],
            'description' => ['nullable', ...TextRules::lines(0, 2000)],
            'topic_id' => ['required', 'uuid'],
            'language' => ['required', 'string', 'in:bn,en'],
            'has_speech' => ['required', 'boolean'],
        ];
    }

    /** @return array{title: string, description: string|null, topic_id: string, language: string, has_speech: bool} */
    public function values(): array
    {
        return [
            'title' => (string) $this->text('title'),
            'description' => $this->text('description'),
            'topic_id' => strtolower((string) $this->text('topic_id')),
            'language' => (string) $this->text('language'),
            'has_speech' => $this->boolean('has_speech'),
        ];
    }
}
