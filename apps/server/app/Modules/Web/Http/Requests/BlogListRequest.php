<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the public blog list (plan-WP-10 decision 22): ?topic= and ?cursor=. Nothing is refused here, because the
 * two "no" answers differ: a topic that is not one of the live ones is the common 404, a cursor that does not fit leads to
 * the first page. BlogController decides both; this class only says what was asked. A parameter the list does not know is
 * ignored, but the list is then no page for a search engine (decision 12).
 */
final class BlogListRequest extends FormRequest
{
    private const string TOPIC = 'topic';

    private const string CURSOR = 'cursor';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function asksTopic(): bool
    {
        return $this->query->has(self::TOPIC);
    }

    /** The topic as it was asked, or null when it is no text (a list, an empty value). */
    public function topic(): ?string
    {
        return $this->text(self::TOPIC);
    }

    public function asksCursor(): bool
    {
        return $this->query->has(self::CURSOR);
    }

    /** The cursor as it was asked; '' when it is no text, which no list accepts. */
    public function cursor(): string
    {
        return $this->text(self::CURSOR) ?? '';
    }

    /** Is this the bare list, or the list of one topic and nothing else? Any other parameter makes it no address of its own. */
    public function isOwnAddress(): bool
    {
        return array_diff($this->query->keys(), [self::TOPIC]) === [];
    }

    private function text(string $name): ?string
    {
        $value = $this->query->all()[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
