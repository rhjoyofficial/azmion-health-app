<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\PickedPerson;
use App\Core\Auth\Contracts\SessionTimeouts;
use App\Core\Sample\SampleMode;
use App\Core\Settings\UnknownSetting;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\AlwaysProp;
use Inertia\Inertia;
use Throwable;

/**
 * The shared Inertia props as an allow-list (plan-WP-06 decision 33, R2, R9): nothing personal
 * reaches every page by accident. Values are closures, resolved when the response is built, so a
 * dev gallery switch set in the controller reaches them. The Blade root view reads forView().
 */
final class SharedUiProps
{
    /** @return array<string, Closure> */
    public static function share(Request $request): array
    {
        return [
            // `name` and `sidebarOpen` left with the starter shell (plan-WP-09 decision 47): the brand prop names the brand.
            'brand' => fn (): array => BrandTheme::for($request)->toProp(UiPreferences::for($request)->locale()),
            'prefs' => fn (): array => UiPreferences::for($request)->toArray(),
            'auth' => fn (): array => [
                'user' => self::user($request),
                // plan-WP-07 decision 34: the menus hide nodes by it (display only, the server authorises).
                'permissions' => self::permissions($request->user()),
            ],
            'sampleMode' => fn (): bool => self::sampleMode(),
            // plan-WP-07 decision 27: the idle limit for the session timeout dialog (types/auth.ts SessionTimeout); null for a
            // guest. Bound by Foundation (IdleLimits); Core names only the contract (R9).
            'sessionTimeout' => fn (): ?array => app()->bound(SessionTimeouts::class) ? app(SessionTimeouts::class)->for($request) : null,
            'sidebar' => fn (): string => UiPreferences::for($request)->sidebar(),
            // plan-WP-09 step 4, lead change L-1: the step-up prompt and the flashed auth problem of a signed-in admin
            // page; null everywhere else. Bound by Foundation (AdminPrompts); Core names only the contract (R9).
            'stepUp' => fn (): ?array => app()->bound(AdminSurfacePrompts::class) ? app(AdminSurfacePrompts::class)->stepUp($request) : null,
            'problem' => fn (): ?array => app()->bound(AdminSurfacePrompts::class) ? app(AdminSurfacePrompts::class)->problem($request) : null,
            // plan-WP-08 decision 2: whose records the patient website shows as picked, for the acting-for bar; null everywhere
            // else. Bound by Accounts; it gives no access (R9: Core names only the contract).
            'pickedPerson' => fn (): ?array => app()->bound(PickedPerson::class) ? app(PickedPerson::class)->for($request) : null,
            // `notices` (plan-WP-07 decision 14, B-V4, N8) is the one shared prop that is not in this list: its value
            // depends on the page being built, so RecoveryCodeNotice provides it (HandleInertiaRequests::handle).
        ];
    }

    /**
     * The shared props of the public website (plan-WP-10 decision 5): the same for everyone who opens the page. Its own
     * list, never share() minus some keys, so a prop added to share() later never reaches the website by itself. It
     * never asks for the user, the session or a permission. SiteGroupTest pins the exact key set.
     *
     * @return array<string, mixed>
     */
    public static function forSite(Request $request): array
    {
        return [
            // The website has no session, so there is never an error to show; the page type still expects the key.
            'errors' => self::noErrors(),
            'brand' => fn (): array => BrandTheme::for($request)->toProp(UiPreferences::for($request)->locale()),
            'prefs' => fn (): array => UiPreferences::for($request)->toArray(),
            'auth' => ['user' => null, 'permissions' => []],
            'sampleMode' => fn (): bool => self::sampleMode(),
        ];
    }

    private static function noErrors(): AlwaysProp
    {
        return Inertia::always((object) []);
    }

    /**
     * The same props without a question to the database, the cache or the session, for the error page when the usual one cannot be
     * made: nobody is signed in, and the ribbon shows (the safe side, as in sampleMode()). From here on the root view reads the
     * same (forView). ErrorPageAloneTest compares the names with those of a usual page.
     *
     * @return array<string, mixed>
     */
    public static function fromRequestAlone(Request $request): array
    {
        $preferences = UiPreferences::fromRequestAlone($request);

        return [
            'errors' => (object) [],
            'notices' => ['recoveryCodeUsed' => null],
            'brand' => BrandTheme::fromRequestAlone($request)->toProp($preferences->locale()),
            'prefs' => $preferences->toArray(),
            'auth' => ['user' => null, 'permissions' => []],
            'sampleMode' => true,
            'sessionTimeout' => null,
            'sidebar' => $preferences->sidebar(),
            'stepUp' => null,
            'problem' => null,
            'pickedPerson' => null,
        ];
    }

    /**
     * What the Blade root view needs, from the same request-scoped reads as the props.
     *
     * @return array{locale: string, theme: string, large_text: bool, low_data: bool, title: string, brand_style: string}
     */
    public static function forView(Request $request): array
    {
        $preferences = UiPreferences::for($request);
        $brand = BrandTheme::for($request);

        return [
            'locale' => $preferences->locale(),
            'theme' => $preferences->theme(),
            'large_text' => $preferences->largeText(),
            'low_data' => $preferences->lowData(),
            'title' => $brand->name($preferences->locale()),
            'brand_style' => $brand->style(),
        ];
    }

    /**
     * The session key the second step puts the codes left in after a recovery-code sign-in (plan-WP-07 decision 14).
     * Read and removed only by RecoveryCodeNotice: it waits until a page that draws the banner has been served.
     */
    public const string RECOVERY_CODE_USED_SESSION_KEY = 'security.recovery_code_used';

    /** The session key of the role a staff user works as (AD-03, plan-WP-07 decision 34). */
    public const string ACTIVE_ROLE_SESSION_KEY = 'auth.active_role';

    /**
     * Exactly five keys (plan-WP-07 decision 34, R9): no phone, PIN, email or secret ever reaches the browser. `name`
     * is the person's display name or the masked phone; `roles` the active role codes; `active_role` the chosen role
     * when the user still holds it, else null (it focuses the menu, never widens the permissions).
     *
     * @return array{id: string, name: string, account_kind: string, roles: list<string>, active_role: string|null}|null
     */
    private static function user(Request $request): ?array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        $roles = self::roleCodes($user);
        $active = $request->hasSession() ? $request->session()->get(self::ACTIVE_ROLE_SESSION_KEY) : null;

        return [
            'id' => $user->id,
            'name' => app(AccountDisplayName::class)->for($user),
            'account_kind' => $user->account_kind,
            'roles' => $roles,
            'active_role' => is_string($active) && in_array($active, $roles, true) ? $active : null,
        ];
    }

    /** @return list<string> the codes of the user's active roles, sorted; none when the database cannot answer */
    private static function roleCodes(User $user): array
    {
        try {
            /** @var list<string> */
            return DB::table('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $user->id)
                ->whereNull('user_roles.revoked_at')
                ->distinct()
                ->orderBy('roles.code')
                ->pluck('roles.code')
                ->all();
        } catch (Throwable) {
            Log::warning('ui: the roles of the signed-in user could not be read, none shared');

            return [];
        }
    }

    /** @return list<string> */
    private static function permissions(mixed $user): array
    {
        return $user instanceof User ? app(PermissionLookup::class)->permissionsFor($user) : [];
    }

    /** spec/08 default is on; before the definitions are seeded the ribbon shows (the safe side). */
    private static function sampleMode(): bool
    {
        try {
            return app(SampleMode::class)->isOn();
        } catch (UnknownSetting) {
            return true;
        } catch (Throwable) {
            // Unreadable settings (database gone): the safe answer is the ribbon on.
            Log::warning('ui: the settings could not be read (system.sample_mode), ribbon shown');

            return true;
        }
    }
}
