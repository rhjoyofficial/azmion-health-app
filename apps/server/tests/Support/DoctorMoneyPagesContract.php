<?php

declare(strict_types=1);

namespace Tests\Support;

/** The props of the pages about the money of doctors, the bank's file and the books (WP-13c): the types in FILES. */
final class DoctorMoneyPagesContract
{
    /** The file of each type of components, below resources/js. */
    private const array FILES = ['EarningsPageComponents' => 'types/earnings-pages.d.ts', 'PayoutPageComponents' => 'types/payout-pages.d.ts'];

    /** What every page gets (App\Core\Ui\SharedUiProps, HandleInertiaRequests). */
    private const array SHARED = ['errors', 'notices', 'brand', 'prefs', 'auth', 'sampleMode', 'sessionTimeout', 'sidebar', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    private static ?PagesContract $reader = null;

    /**
     * Every mismatch between $props, as the page got them, and the page type of $component, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function mismatches(string $component, array $props): array
    {
        self::$reader ??= new PagesContract([...array_values(self::FILES), 'types/auth-pages.d.ts', 'types/accounts-pages.d.ts', 'kit/data/list-query.ts'], strict: true);

        $pages = array_merge(...array_map(self::$reader->membersOf(...), array_keys(self::FILES)));

        return self::$reader->mismatches($pages[$component][1], array_diff_key($props, array_flip(self::SHARED)));
    }
}
