<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use LogicException;

/**
 * The stored blocks of a CMS text as the website sends them (SiteBlock in types/site-pages.d.ts; plan-WP-10 decisions 31, 32
 * and 40). Signatures of round 1: group A builds the bodies, tests first. No route calls them before that.
 *
 * What the bodies must hold:
 * - each block is built key by key, never passed through: an unknown key of a stored block would be published with it;
 * - every href goes through SafeHref::rebuild() again, and a link into /admin, /api, /dev or /horizon is sent without href;
 * - a picture that was taken back sends an empty alt and no caption (`missing: gone`); a stored fileId is never a key;
 * - in low data the smallest copy, and only when it is at most low_data.image_max_kb (`missing: low_data`).
 */
final class SiteBlocks
{
    /**
     * All pictures of the blocks are looked up in one query (Admin's CmsImageCopies::forFiles()).
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public function build(array $blocks, bool $lowData): array
    {
        throw new LogicException('SiteBlocks::build() is built by group A of WP-10.');
    }

    /**
     * One picture outside a text (SitePicture): the hero of the home page, the picture of a post in the list. Null when
     * it was taken back or is too large for low data.
     *
     * @return array{url: string, copies: list<array{url: string, width: int}>}|null
     */
    public function picture(string $fileId, bool $lowData): ?array
    {
        throw new LogicException('SiteBlocks::picture() is built by group A of WP-10.');
    }
}
