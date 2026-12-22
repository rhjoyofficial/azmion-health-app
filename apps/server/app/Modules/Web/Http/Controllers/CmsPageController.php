<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Modules\Admin\Actions\ReadLiveCms;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/{slug} (site.page): a live CMS entry of kind `page`. Stub of round 1: only which slug has a page, no data yet.
 * `home` and `services` have an address of their own, so they answer 404 here (plan-WP-10 decision 17).
 */
final class CmsPageController
{
    /** Pages another route shows: one address for one text. */
    private const array OWN_ADDRESS = ['home', 'services'];

    public function __construct(private readonly ReadLiveCms $reader) {}

    public function __invoke(string $locale, string $slug): Response
    {
        $page = in_array($slug, self::OWN_ADDRESS, true) ? null : $this->reader->page($slug, $locale);
        if ($page === null || $page['kind'] !== 'page') {
            abort(404);
        }

        return Inertia::render('website/cms-page');
    }
}
