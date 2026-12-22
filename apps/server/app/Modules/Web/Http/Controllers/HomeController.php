<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale} (site.home). Stub of round 1: the page without its data (plan-WP-10 decision 18). */
final class HomeController
{
    public function __invoke(string $locale): Response
    {
        return Inertia::render('website/home');
    }
}
