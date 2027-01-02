<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Directory\DoctorNow;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Education\Actions\ReadPublicVideos;

/**
 * The top menu and the footer of the website, and its buttons that lead into other work packages (plan-WP-10 decisions
 * 18, 19 and 29). Defined in code: a link to a CMS page stands only while that page is live in this language, a link to
 * another work package's page only when its named route exists, "Health videos" only while one is public in this language
 * (decision 24). A missing link leaves no trace.
 *
 * The order of the menu is its rank (lead decision K1): the kit shows the first links that fit on one line. "Health videos"
 * stands last in the menu, and last of the help column in the footer.
 */
final class SiteLinks
{
    /** WP-12: book one doctor (takes the doctor id). */
    public const string BOOK_ROUTE = 'app.book.doctor';

    /** WP-12: the instant queue. */
    public const string INSTANT_ROUTE = 'app.instant.start';

    /** WP-11: a doctor signs up. */
    public const string DOCTOR_SIGN_UP_ROUTE = 'console.sign-up';

    /** WP-23: the videos of a signed-in patient. */
    public const string VIDEOS_ROUTE = 'app.videos.index';

    /** plan-WP-15 decisions 32 and 33. */
    public const string CONTACT_ROUTE = 'site.contact';

    public const string EMERGENCY_ROUTE = 'site.emergency';

    /** Website pages of other work packages. ASSUMPTION: their plans do not exist yet, so the names are proposals. */
    public const string PARTNERS_ROUTE = 'site.partners';

    public const string VERIFY_ROUTE = 'site.verify';

    /** The word of the link to the public videos, in the menu, in the footer and on the card of the home page. */
    public const string VIDEOS_WORD = 'nav.patient.videos';

    /** Word => ['route', name] always or once it exists, ['page' or 'legal', slug] while live, ['videos', name] while one is public. */
    private const array MENU = [
        'nav.website.find_doctor' => ['route', 'site.doctors'],
        'nav.website.services' => ['route', 'site.services'],
        'nav.website.how_it_works' => ['page', 'how-it-works'],
        'nav.website.faq' => ['route', 'site.faq'],
        'nav.website.for_doctors' => ['page', 'for-doctors'],
        'nav.website.perks' => ['page', 'perks'],
        'nav.website.blog' => ['route', 'site.blog'],
        self::VIDEOS_WORD => ['videos', 'site.videos'],
    ];

    private const array FOOTER = [
        'nav.footer.col.service' => [
            'nav.website.find_doctor' => ['route', 'site.doctors'],
            'nav.website.services' => ['route', 'site.services'],
            'nav.website.how_it_works' => ['page', 'how-it-works'],
            'nav.footer.prices' => ['page', 'prices'],
            'nav.website.perks' => ['page', 'perks'],
        ],
        'nav.footer.col.company' => [
            'nav.footer.about' => ['page', 'about'],
            'nav.website.for_doctors' => ['page', 'for-doctors'],
            'nav.footer.partners' => ['route', self::PARTNERS_ROUTE],
            'nav.footer.careers' => ['page', 'careers'],
        ],
        'nav.footer.col.help' => [
            'nav.website.faq' => ['route', 'site.faq'],
            'nav.website.blog' => ['route', 'site.blog'],
            'nav.footer.contact' => ['route', self::CONTACT_ROUTE],
            'nav.footer.hospitals' => ['route', self::EMERGENCY_ROUTE],
            'nav.footer.verify_rx' => ['route', self::VERIFY_ROUTE],
            self::VIDEOS_WORD => ['videos', 'site.videos'],
        ],
        'nav.footer.col.legal' => [
            'nav.footer.legal' => ['route', 'site.legal'],
            'nav.footer.consent' => ['route', 'site.legal.consent'],
            'nav.footer.terms' => ['legal', 'terms'],
            'nav.footer.privacy' => ['legal', 'privacy'],
            'nav.footer.refund' => ['legal', 'refund'],
        ],
    ];

    public function __construct(private readonly ReadLiveCms $cms, private readonly ReadPublicVideos $videos) {}

    /**
     * Menu and footer of one language: three light reads, on every page view; two while the videos are switched off.
     *
     * @return array{menu: list<array{href: string, labelKey: string}>, footer: list<array{titleKey: string, links: list<array{href: string, labelKey: string}>}>}
     */
    public function frame(string $locale): array
    {
        return self::build($locale, [
            'page' => array_column($this->cms->liveSlugs('page', $locale), 'slug'),
            'legal' => array_column($this->cms->liveSlugs('legal', $locale), 'slug'),
            'videos' => $this->videos->any($locale) ? ['site.videos'] : [],
        ]);
    }

    /**
     * The same without any read, for a page that must show while the database is gone: the links that need no question.
     *
     * @return array{menu: list<array{href: string, labelKey: string}>, footer: list<array{titleKey: string, links: list<array{href: string, labelKey: string}>}>}
     */
    public static function fixed(string $locale): array
    {
        return self::build($locale, ['page' => [], 'legal' => [], 'videos' => []]);
    }

    /** "See a doctor now", or null while it is not sold: no promise the product cannot keep (lead decision K6). */
    public static function seeDoctorNow(): ?string
    {
        return app(DoctorNow::class)->isOffered() ? SiteUrl::other(self::INSTANT_ROUTE) : null;
    }

    /** "Book" on a doctor: the booking of that doctor, until it exists the patient home, where a guest meets sign-in. */
    public static function book(string $doctorId): string
    {
        return SiteUrl::other(self::BOOK_ROUTE, ['doctor' => $doctorId]) ?? '/app';
    }

    /** The sign-up of a doctor, or null until WP-11 has it. */
    public static function doctorSignUp(): ?string
    {
        return SiteUrl::other(self::DOCTOR_SIGN_UP_ROUTE);
    }

    /**
     * @param  array{page: list<string>, legal: list<string>, videos: list<string>}  $live  the slugs that are live in this language, and the route of the videos
     * @return array{menu: list<array{href: string, labelKey: string}>, footer: list<array{titleKey: string, links: list<array{href: string, labelKey: string}>}>}
     */
    private static function build(string $locale, array $live): array
    {
        $footer = [];
        foreach (self::FOOTER as $titleKey => $column) {
            $links = self::links($column, $locale, $live);
            if ($links !== []) {
                $footer[] = ['titleKey' => $titleKey, 'links' => $links];
            }
        }

        return ['menu' => self::links(self::MENU, $locale, $live), 'footer' => $footer];
    }

    /**
     * @param  array<string, array{string, string}>  $words
     * @param  array{page: list<string>, legal: list<string>, videos: list<string>}  $live
     * @return list<array{href: string, labelKey: string}>
     */
    private static function links(array $words, string $locale, array $live): array
    {
        $links = [];
        foreach ($words as $labelKey => [$kind, $name]) {
            $href = match (true) {
                $kind === 'route' => SiteUrl::has($name) ? SiteUrl::path($name, $locale) : null,
                ! in_array($name, $live[$kind] ?? [], true) => null,
                $kind === 'videos' => SiteUrl::path($name, $locale),
                default => SiteUrl::path($kind === 'legal' ? 'site.legal.page' : 'site.page', $locale, ['slug' => $name]),
            };
            if ($href !== null) {
                $links[] = ['href' => $href, 'labelKey' => $labelKey];
            }
        }

        return $links;
    }
}
