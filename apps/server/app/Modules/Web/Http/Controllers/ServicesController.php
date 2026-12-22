<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/services (site.services). Stub of round 1: the page without its data. */
final class ServicesController
{
    public function __invoke(string $locale): Response
    {
        return Inertia::render('website/services');
    }
}
