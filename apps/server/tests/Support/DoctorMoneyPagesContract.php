<?php

declare(strict_types=1);

namespace Tests\Support;

/** The props of the pages about the money of doctors, the bank's file and the books (WP-13c), and about discounts (WP-14): the types in FILES. */
final class DoctorMoneyPagesContract
{
    /** The file of each type of components, below resources/js. */
    private const array FILES = ['EarningsPageComponents' => 'types/earnings-pages.d.ts', 'PayoutPageComponents' => 'types/payout-pages.d.ts', 'BankPageComponents' => 'types/bank-pages.d.ts',
        'PerkPageComponents' => 'types/perks-pages.d.ts'];

    /** What every page gets (App\Core\Ui\SharedUiProps, HandleInertiaRequests). */
    private const array SHARED = ['errors', 'notices', 'brand', 'prefs', 'auth', 'sampleMode', 'sessionTimeout', 'sidebar', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    /** And every page of the admin (AdminSurfacePrompts); a page of a doctor names them in its own type. */
    private const array ADMIN = ['stepUp', 'problem'];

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

        $shared = str_starts_with($component, 'admin/') ? [...self::SHARED, ...self::ADMIN] : self::SHARED;

        return self::$reader->mismatches($pages[$component][1], array_diff_key($props, array_flip($shared)));
    }
}
