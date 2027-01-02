<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions;

use App\Modules\Education\Support\ShowableVideo;
use stdClass;

/**
 * The health videos anybody may see, on the public website (plan-WP-10 decision 24): the rule of ShowableVideo, and `is_public`, which by
 * the CHECK of the table means published.
 *
 * @phpstan-import-type Card from ShowableVideo as ShownCard
 * @phpstan-import-type Found from ShowableVideo
 *
 * @phpstan-type Card ShownCard
 */
final class ReadPublicVideos extends ShowableVideo
{
    protected function audience(): string
    {
        return 'v.is_public';
    }

    /**
     * One video under its own language: an address of the website stands in one language.
     *
     * @return Found|null
     */
    public function find(string $id, string $locale): ?array
    {
        return $this->one($id, $locale, $locale);
    }

    /**
     * Every public video of one language for the sitemap, newest first.
     *
     * @return list<array{id: string, publishedOn: string}>
     */
    public function sitemapEntries(string $locale): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return array_values($this->newest($this->shown($locale))->select(['v.id', 'v.published_at'])->get()
            ->map(fn (stdClass $row): array => ['id' => $row->id, 'publishedOn' => self::day($row->published_at)])
            ->all());
    }
}
