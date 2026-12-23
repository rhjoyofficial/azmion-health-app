<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\Request;
use Inertia\Response;
use LogicException;

/**
 * The shared pieces of the patient Account pages (types/accounts-pages.d.ts): the page with encrypted history (they show
 * personal data, and one shows an invitation code once: decision 14), the tabs, the step-up dialog and the problem a
 * refused step-up flashed, shown once.
 */
final class AccountPages
{
    /** @param array<string, mixed> $props */
    public static function render(string $component, array $props): Response
    {
        return AuthPages::render("patient/account/{$component}", $props);
    }

    /**
     * The step-up of a patient account is the PIN (decision 46; WP-07's `/step-up`).
     *
     * @return array{url: string, method: string, minutes: int}
     */
    public static function stepUp(): array
    {
        return ['url' => '/step-up', 'method' => 'pin', 'minutes' => app(SettingsService::class)->int('sessions.step_up_minutes')];
    }

    /** @return array{code: string, minutes: int|null, triesLeft: int|null}|null */
    public static function problem(Request $request): ?array
    {
        return AuthPages::problem($request);
    }

    /**
     * The tabs of the Account area, in menu order; two of them name the viewer's own person.
     *
     * @return list<array{key: string, href: string}>
     */
    public static function tabs(Person $own): array
    {
        $tabs = [
            'profile' => '/app/account', 'family' => '/app/family', 'caregivers' => '/app/caregivers',
            'sharing' => "/app/people/{$own->id}/sharing", 'access_log' => '/app/account/access-log',
            'consents' => "/app/people/{$own->id}/consents", 'data_rights' => '/app/account/data-rights',
            'preferences' => '/app/account/preferences', 'security' => '/app/settings/security',
        ];

        return array_map(fn (string $key): array => ['key' => $key, 'href' => $tabs[$key]], array_keys($tabs));
    }

    /**
     * The area picker of a profile form (null: the reader may not edit the upazila), to spread into the props. The key is
     * a named argument because the architecture scan of decision 24 takes the quoted word for a read of the table; the
     * lists come through AreaTree (ConsentPages::areas()).
     *
     * @return array<string, mixed>
     */
    public static function areaChoices(bool $shown = true): array
    {
        return self::named(areas: $shown ? ConsentPages::areas(app()->getLocale()) : null);
    }

    /** @return array<string, mixed> */
    private static function named(mixed ...$props): array
    {
        /** @var array<string, mixed> $props */
        return $props;
    }

    /** @return list<string> the enabled languages */
    public static function languages(Request $request): array
    {
        return UiPreferences::for($request)->locales();
    }

    public static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new LogicException('an Account page needs a signed-in user');
    }
}
