<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Modules\Admin\Actions\ReadLiveCms;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/legal (site.legal), /legal/consent (site.legal.consent) and /legal/{slug} (site.legal.page). Stub of
 * round 1: which legal text is live, no data yet.
 */
final class LegalController
{
    public function __construct(private readonly ReadLiveCms $reader) {}

    public function index(string $locale): Response
    {
        return Inertia::render('website/legal-index');
    }

    public function consent(string $locale): Response
    {
        return Inertia::render('website/legal-consent');
    }

    public function show(string $locale, string $slug): Response
    {
        $page = $this->reader->page($slug, $locale);
        if ($page === null || $page['kind'] !== 'legal') {
            abort(404);
        }

        return Inertia::render('website/legal-page');
    }
}
