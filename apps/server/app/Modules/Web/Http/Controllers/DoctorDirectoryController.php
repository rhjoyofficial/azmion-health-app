<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\InvalidListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Web\Http\Requests\DoctorSearchRequest;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/doctors (site.doctors): the public doctors with the filters of FR-BKG-01 (plan-WP-10 decision 28). */
final class DoctorDirectoryController
{
    public function __construct(
        private readonly PublicDoctorDirectory $doctors,
        private readonly SettingsService $settings,
        private readonly SiteProps $props,
    ) {}

    public function __invoke(DoctorSearchRequest $request, string $locale): Response|RedirectResponse
    {
        try {
            $page = $this->doctors->list($request->filters(), $locale, $request->cursor(), $this->perPage($request));
        } catch (InvalidListQuery) {
            // Its own answer keeps a message in a session and goes back to the Referer; the website has neither.
            return $request->toFirstPage();
        }

        $options = $request->options();
        $seo = new Seo(
            title: Words::get('site.doctors.heading'),
            description: Words::get('site.doctors.intro'),
            canonical: SiteUrl::path('site.doctors', $locale),
            alternates: ['bn' => SiteUrl::path('site.doctors', 'bn'), 'en' => SiteUrl::path('site.doctors', 'en')],
            mayBeIndexed: $request->query->count() === 0,
        );

        return Inertia::render('website/doctors', [
            ...$this->props->page($request, $seo),
            'doctors' => array_map(fn (DoctorCard $doctor): array => [
                'doctor' => $doctor->toArray(),
                'href' => SiteUrl::path('site.doctors.show', $locale, ['doctor' => $doctor->id]),
            ], $page->items),
            'listHref' => SiteUrl::path('site.doctors', $locale),
            'filters' => $request->shown(),
            'options' => ['specialities' => $options->specialities, 'languages' => $options->languages, 'sexes' => $options->sexes],
            'availableDays' => $request->days(),
            'previousCursor' => $page->prevCursor,
            'nextCursor' => $page->nextCursor,
        ]);
    }

    private function perPage(DoctorSearchRequest $request): int
    {
        $size = $this->settings->int('site.doctors_per_page');
        $preferences = UiPreferences::for($request);

        return $preferences->lowData() ? min($size, $preferences->lowDataPageSize()) : $size;
    }
}
