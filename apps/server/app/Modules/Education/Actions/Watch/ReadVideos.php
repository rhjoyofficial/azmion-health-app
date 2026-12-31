<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Watch;

use App\Modules\Education\Support\ShowableVideo;

/**
 * The health videos for who is signed in (plan-WP-23 decision 20): everything that is published, on the website or not.
 *
 * @phpstan-import-type Found from ShowableVideo
 */
final class ReadVideos extends ShowableVideo
{
    protected function audience(): string
    {
        return "v.status = 'published'";
    }

    /**
     * One video in any language: an address that somebody sent works.
     *
     * @return Found|null
     */
    public function find(string $id, string $locale): ?array
    {
        return $this->one($id, null, $locale);
    }
}
