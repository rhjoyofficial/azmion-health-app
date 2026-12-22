<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/doctors (site.doctors). Stub of round 1: the page without its data. */
final class DoctorDirectoryController
{
    public function __invoke(string $locale): Response
    {
        return Inertia::render('website/doctors');
    }
}
