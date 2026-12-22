<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Directory\PublicDoctorDirectory;
use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/doctors/{doctor} (site.doctors.show). Stub of round 1: only who has a public page, no data yet. */
final class DoctorProfileController
{
    public function __construct(private readonly PublicDoctorDirectory $doctors) {}

    public function __invoke(string $locale, string $doctor): Response
    {
        $this->doctors->find($doctor, $locale) ?? abort(404);

        return Inertia::render('website/doctor');
    }
}
