<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/faq (site.faq). Stub of round 1: the page without its data. */
final class FaqController
{
    public function __invoke(string $locale): Response
    {
        return Inertia::render('website/faq');
    }
}
