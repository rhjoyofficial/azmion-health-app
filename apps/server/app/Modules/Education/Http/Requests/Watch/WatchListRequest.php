<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests\Watch;

use App\Core\Http\InvalidListQuery;
use App\Core\Ui\UiPreferences;
use App\Modules\Education\Http\Requests\VideoRequest;
use Illuminate\Support\Str;

/**
 * What the list of a signed-in person may ask for: one language (that of the page when none is named), a topic, words of the title and a
 * place in the list. A bad part is an InvalidListQuery: the page opens again without it, the app gets a 422 (as every list).
 */
final class WatchListRequest extends VideoRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /** @throws InvalidListQuery */
    public function language(): string
    {
        $language = $this->part('language');

        return match (true) {
            $language === null => UiPreferences::for($this)->locale(),
            in_array($language, ['bn', 'en'], true) => $language,
            default => throw InvalidListQuery::field('language', 'This language does not exist.'),
        };
    }

    /**
     * @param  list<array{key: string, name: string}>  $topics  those that have a video in this language
     *
     * @throws InvalidListQuery
     */
    public function topic(array $topics): ?string
    {
        $topic = $this->part('topic');
        if ($topic !== null && ! in_array($topic, array_column($topics, 'key'), true)) {
            throw InvalidListQuery::field('topic', 'This topic does not exist.');
        }

        return $topic;
    }

    /**
     * 2 to 60 characters, none of them a control character.
     *
     * @throws InvalidListQuery
     */
    public function search(): ?string
    {
        $q = $this->part('q');
        if ($q !== null && preg_match('/\A\P{Cc}{2,60}\z/u', $q) !== 1) {
            throw InvalidListQuery::field('q', 'A search has 2 to 60 characters.');
        }

        return $q;
    }

    /** @throws InvalidListQuery */
    public function cursor(): ?string
    {
        $cursor = $this->part('cursor');
        if ($cursor !== null && ! Str::isUuid($cursor)) {
            throw InvalidListQuery::field('cursor', 'This place in the list does not exist.');
        }

        return $cursor;
    }

    private function part(string $name): ?string
    {
        $value = $this->query->all()[$name] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw InvalidListQuery::field($name, 'One value is needed.');
        }

        return trim((string) $value) === '' ? null : trim((string) $value);
    }
}
