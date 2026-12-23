<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentPages;

/**
 * The consent texts patients agree to, as anybody may read them on the public website (plan-WP-10 decision 23, FR-WEB-03):
 * of each patient text the newest PUBLISHED version in this language, the required ones first. A draft, a retired text and
 * a text for doctors, invited people or partners never leave through here. Paragraphs and the draft mark come from
 * ConsentPages, so the sign-up page and the website cannot disagree about a text.
 */
final class PublishedConsentTexts
{
    /** @return list<array{title: string, version: int, paragraphs: list<string>, isDraft: bool}> */
    public function handle(string $locale): array
    {
        $newest = ConsentDocument::query()
            ->select(['key', 'version', 'title', 'body', 'is_required'])
            ->where('audience', 'patient')->where('status', 'published')->where('locale', $locale)
            ->distinct(['key'])->orderBy('key')->orderByDesc('version')
            ->get()
            ->sortBy([['is_required', 'desc'], ['key', 'asc']])
            ->keyBy(fn (ConsentDocument $text): string => (string) $text->key);

        return array_map(fn (array $text): array => [
            'title' => $text['title'], 'version' => $text['version'], 'paragraphs' => $text['body'], 'isDraft' => $text['isDraft'],
        ], ConsentPages::documents($newest));
    }
}
