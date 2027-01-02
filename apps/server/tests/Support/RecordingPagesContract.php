<?php

declare(strict_types=1);

namespace Tests\Support;

/** The contract of the pages of recordings, `resources/js/types/recording-pages.d.ts` (plan-WP-16, 16b). */
final class RecordingPagesContract
{
    /** The component of each page and the type of its props. */
    public const array PAGES = [
        'patient/recordings/index' => 'RecordingListPage',
        'patient/recordings/show' => 'RecordingPage',
        'console/recordings/show' => 'RecordingPage',
        'console/quality' => 'OwnQualityPage',
        'admin/recording-rules' => 'RecordingRulesPage',
        'admin/recording-requests' => 'RecordingRequestsPage',
        'admin/emergency-access' => 'EmergencyReviewsPage',
        'admin/incidents/new' => 'IncidentFormPage',
        'console/incidents/new' => 'IncidentFormPage',
        'admin/incidents/list' => 'IncidentsPage',
        'console/incidents/list' => 'IncidentsPage',
        'admin/incidents/one' => 'IncidentPage',
        'console/incidents/one' => 'IncidentPage',
        'admin/quality-reviews/index' => 'QualityReviewsPage',
        'admin/quality-reviews/show' => 'QualityReviewPage',
    ];

    private static ?PagesContract $reader = null;

    /** Every mismatch of the page behind $url, for whoever is signed in. @return array{0: string, 1: list<string>, 2: array<string, mixed>} component, mismatches, props */
    public static function page(string $url): array
    {
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);
        $type = self::PAGES[$page['component']];
        $props = array_intersect_key($page['props'], self::reader()->membersOf($type));

        // The reader knows no choice between two objects and no Record: what every list of ours is wrapped in has tests of its own.
        $wrong = array_filter(self::reader()->mismatches($type, $props), static fn (string $one): bool => preg_match('/\.(meta: not PageMeta \| CursorMeta|links: not Record<string, string \| null>)$/D', $one) !== 1);

        return [$page['component'], array_values($wrong), $props];
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(['types/recording-pages.d.ts', 'kit/data/list-query.ts'], strict: true);
    }
}
