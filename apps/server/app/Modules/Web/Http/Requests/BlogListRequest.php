<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the public blog list (plan-WP-10 decision 22): ?topic= and ?cursor=. Nothing is refused here, because the
 * two "no" answers differ: a topic that is not one of the live ones is the common 404, a cursor that does not fit leads to
 * the first page. An empty topic is no topic (decision 8). BlogController decides both; this class only says what was
 * asked. A parameter the list does not know is ignored, but the list is then no page for a search engine (decision 12).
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
        return ! in_array($this->query->all()[self::TOPIC] ?? '', ['', null], true);
    }

    /** The topic as it was asked, or null when it is no text (a list) or empty. */
    public function topic(): ?string
    {
        return $this->asksTopic() ? $this->text(self::TOPIC) : null;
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
        $asked = $this->query->keys();

        return $asked === [] || ($asked === [self::TOPIC] && $this->topic() !== null);
    }

    private function text(string $name): ?string
    {
        $value = $this->query->all()[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
