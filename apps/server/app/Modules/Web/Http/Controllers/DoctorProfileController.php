<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Support\Actions\Reviews\PublicReviews;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/doctors/{doctor} (site.doctors.show): the public profile of one doctor (plan-WP-10 decision 29). A doctor a
 * guest may not see, an unknown id and a word that is no id are the same common 404.
 */
final class DoctorProfileController
{
    public function __construct(
        private readonly PublicDoctorDirectory $doctors,
        private readonly SiteProps $props,
        private readonly PublicReviews $reviews,
    ) {}

    public function __invoke(Request $request, string $locale, string $doctor): Response
    {
        $profile = $this->doctors->find($doctor, $locale) ?? abort(404);
        // Every address is made from the id the contract gives back, never from what was typed.
        $id = $profile->card->id;
        $path = fn (string $language): string => SiteUrl::path('site.doctors.show', $language, ['doctor' => $id]);

        return Inertia::render('website/doctor', [
            ...$this->props->page($request, new Seo(
                title: self::title($profile->card),
                canonical: $path($locale),
                alternates: ['bn' => $path('bn'), 'en' => $path('en')],
            )),
            'doctor' => $profile->toArray(),
            'reviews' => $this->reviews->of($id),
            'bookHref' => SiteLinks::book($id),
        ]);
    }

    /**
     * "Dr. Rahima Khatun, Cardiology", the title and the description of the head. Nothing else of a doctor may stand there:
     * copies of a head stay with other companies after a doctor has left (Seo).
     */
    private static function title(DoctorCard $doctor): string
    {
        $name = trim("{$doctor->title} {$doctor->name}");

        return implode(', ', array_filter([$name, trim($doctor->specialities[0] ?? '')], fn (string $part): bool => $part !== ''));
    }
}
