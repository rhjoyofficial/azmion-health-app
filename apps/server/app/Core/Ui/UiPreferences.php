<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The interface preferences of one request (plan-WP-06 decisions 17, 18, 20, R1, R14, R23):
 * language, digits, number grouping, large text, low data, theme and the sidebar state.
 *
 * Order: gallery override (dev only) > cookie > the signed-in person's own choice > setting > built-in default.
 * A users column (locale, digits, low_data_mode, large_text) is read only while its name is in `users.ui_chosen`
 * (plan-WP-08 decision 10): every column has a database default, which would beat the settings for everyone (R1).
 * Every cookie value is allow-listed before it is used anywhere (R23).
 *
 * On the public website the language in the address wins over all of it (plan-WP-10 decision 4): SiteLocale puts it on the
 * request as ADDRESS_LOCALE. And on a request that carries the site mark (SiteRobotsHeader::isSiteRequest()) nothing here
 * may ever call $request->user() (decision 5): these pages are the same for everyone, and the question alone wakes the
 * session guard and its remember-me cookie. SiteGroupTest counts the calls.
 */
final class UiPreferences
{
    public const array LOCALES = ['bn', 'en'];

    /** Surfaces whose default language is lang.staff_default; any other surface is a patient one. */
    public const array STAFF_SURFACES = ['console', 'admin', 'lite'];

    public const string LOCALE_COOKIE = 'locale';

    /** The request attribute that holds the language of a website address, set by the Web module's SiteLocale. */
    public const string ADDRESS_LOCALE = 'core.address_locale';

    public const string SIDEBAR_COOKIE = 'dorodi_sidebar';

    public const string LARGE_TEXT_COOKIE = 'dorodi_large_text';

    public const string LOW_DATA_COOKIE = 'dorodi_low_data';

    public const string THEME_COOKIE = 'appearance';

    private const int ONE_YEAR_MINUTES = 365 * 24 * 60;

    /** @var array<string, mixed> */
    private array $memo = [];

    private function __construct(
        private readonly Request $request,
        private readonly UiSettings $settings,
        private readonly ?UiOverrides $overrides,
        private readonly bool $isAlone = false,
    ) {}

    /** One instance per request, kept on the request (a stale instance never crosses requests). */
    public static function for(Request $request): self
    {
        $existing = $request->attributes->get(self::class);
        if ($existing instanceof self) {
            return $existing;
        }

        $preferences = new self($request, app(UiSettings::class), UiOverrides::of($request));
        $request->attributes->set(self::class, $preferences);

        return $preferences;
    }

    /**
     * The one place that makes the `locale` cookie (plan-WP-10 decision 6; an architecture test keeps it so). The website's
     * language link writes the same cookie in the browser, and a browser silently drops a script write over an HttpOnly
     * cookie of that name, so it is not HttpOnly: it holds `bn` or `en`, is allow-listed on every read and grants nothing.
     * Host-only, path / and lax like the script write, never the domain or path of the session cookie: two cookies of one
     * name would fight. Secure follows the request.
     */
    public static function localeCookie(string $locale): Cookie
    {
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('The locale cookie holds a language of the app only.');
        }

        return new Cookie(
            self::LOCALE_COOKIE,
            $locale,
            app(Clock::class)->now()->addDays(365),
            path: '/',
            domain: null,
            secure: null,
            httpOnly: false,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    /**
     * The cookie of a switch (LARGE_TEXT_COOKIE, LOW_DATA_COOKIE), as kit/theme/switch-cookies.ts writes it: a script must be able to change it.
     *
     * @param  non-empty-string  $name
     */
    public static function switchCookie(string $name, bool $isOn): Cookie
    {
        return cookie($name, $isOn ? '1' : '0', self::ONE_YEAR_MINUTES, httpOnly: false);
    }

    /**
     * What this person saved, for the browser they sign in with: a cookie beats the saved choice, so one of somebody who used
     * this browser before would hide it. Language and text size only: low data belongs to the line and the device. A column
     * they never chose, and a language that is switched off, give no cookie.
     *
     * @return list<Cookie>
     */
    public static function savedCookies(Request $request, User $user): array
    {
        $chosen = $user->ui_chosen;
        $locale = (string) $user->locale;

        return [
            ...(in_array('locale', $chosen, true) && in_array($locale, self::for($request)->locales(), true) ? [self::localeCookie($locale)] : []),
            ...(in_array('large_text', $chosen, true) ? [self::switchCookie(self::LARGE_TEXT_COOKIE, (bool) $user->large_text)] : []),
        ];
    }

    /**
     * The preferences of this request from here on without a question to the database, the cache or the session: the cookies, else
     * the default of the surface. For the error page when the usual one cannot be made (App\Http\Errors\ErrorPages). What this
     * request has read already stays.
     */
    public static function fromRequestAlone(Request $request): self
    {
        $before = $request->attributes->get(self::class);
        $preferences = new self($request, UiSettings::builtIn(), UiOverrides::of($request), isAlone: true);
        $preferences->memo = $before instanceof self ? $before->memo : [];
        $request->attributes->set(self::class, $preferences);

        return $preferences;
    }

    /** `surface` route default: website, patient, console, admin, lite; none counts as patient. */
    public function surface(): string
    {
        $surface = $this->request->route()?->parameter('surface');

        return is_string($surface) ? $surface : 'patient';
    }

    /** @return list<string> the enabled languages (lang.enabled), at least one */
    public function locales(): array
    {
        return $this->memo['locales'] ??= (function (): array {
            $enabled = $this->settings->get('lang.enabled', self::LOCALES, fn (mixed $v): bool => is_array($v)
                && array_is_list($v) && $v !== [] && array_diff($v, self::LOCALES) === []);

            return array_values(array_intersect(self::LOCALES, is_array($enabled) ? $enabled : self::LOCALES));
        })();
    }

    public function locale(): string
    {
        // Read at each call, before the kept value: something may have asked for the language before SiteLocale ran.
        $address = $this->request->attributes->get(self::ADDRESS_LOCALE);
        if (is_string($address) && in_array($address, $this->locales(), true)) {
            return $address;
        }

        return $this->memo['locale'] ??= (function (): string {
            $enabled = $this->locales();

            foreach ([$this->overrides?->locale, $this->request->cookie(self::LOCALE_COOKIE), $this->chosen('locale')] as $chosen) {
                if (is_string($chosen) && in_array($chosen, $enabled, true)) {
                    return $chosen;
                }
            }

            $default = in_array($this->surface(), self::STAFF_SURFACES, true)
                ? $this->settings->oneOf('lang.staff_default', 'en', self::LOCALES)
                : $this->settings->oneOf('lang.patient_default', 'bn', self::LOCALES);

            return in_array($default, $enabled, true) ? $default : $enabled[0];
        })();
    }

    public function digits(): string
    {
        $override = $this->overrides?->digits;
        if (in_array($override, ['latin', 'bangla'], true)) {
            return $override;
        }

        $chosen = $this->chosen('digits');
        if (in_array($chosen, ['latin', 'bangla'], true)) {
            return $chosen;
        }

        return $this->memo['digits'] ??= $this->settings->oneOf('lang.digits', 'latin', ['latin', 'bangla']);
    }

    public function numberGrouping(): string
    {
        return $this->memo['grouping'] ??= $this->settings->oneOf('lang.number_grouping', 'lakh', ['lakh', 'international']);
    }

    public function largeText(): bool
    {
        return $this->overrides->largeText
            ?? $this->cookieFlag(self::LARGE_TEXT_COOKIE)
            ?? $this->chosenFlag('large_text')
            ?? ($this->memo['large'] ??= $this->settings->bool('ui.large_text_default', false));
    }

    public function lowData(): bool
    {
        return $this->overrides->lowData
            ?? $this->cookieFlag(self::LOW_DATA_COOKIE)
            ?? $this->chosenFlag('low_data_mode')
            ?? ($this->memo['low'] ??= $this->settings->bool('low_data.default_on', false));
    }

    /** Rows per page when low data is on (low_data.page_size, 5 to 50). */
    public function lowDataPageSize(): int
    {
        $size = $this->settings->get('low_data.page_size', 10, fn (mixed $v): bool => is_int($v) && $v >= 5 && $v <= 50);

        return is_int($size) ? $size : 10;
    }

    /** light (default for every surface, decision 6), dark or system. */
    public function theme(): string
    {
        foreach ([$this->overrides?->theme, $this->request->cookie(self::THEME_COOKIE)] as $chosen) {
            if (in_array($chosen, ['light', 'dark', 'system'], true)) {
                return $chosen;
            }
        }

        return 'light';
    }

    /** expanded (default) or rail. */
    public function sidebar(): string
    {
        return $this->request->cookie(self::SIDEBAR_COOKIE) === 'rail' ? 'rail' : 'expanded';
    }

    /**
     * The `prefs` shared prop.
     *
     * @return array{locale: string, locales: list<string>, digits: string, number_grouping: string, large_text: bool, low_data: bool, theme: string}
     */
    public function toArray(): array
    {
        return [
            'locale' => $this->locale(),
            'locales' => $this->locales(),
            'digits' => $this->digits(),
            'number_grouping' => $this->numberGrouping(),
            'large_text' => $this->largeText(),
            'low_data' => $this->lowData(),
            'theme' => $this->theme(),
        ];
    }

    /** What the signed-in person chose for this column; null for a guest, on the public website and for a column they never chose. */
    private function chosen(string $column): mixed
    {
        // A page of the public website never asks who is reading (plan-WP-10 decision 5).
        if (SiteRobotsHeader::isSiteRequest($this->request)) {
            return null;
        }
        // A web address without a session (a picture) knows nobody, and asking would wake the session guard and its remember-me cookie.
        if ($this->isAlone || (! $this->request->hasSession() && ! $this->request->is('api/*'))) {
            return null;
        }

        $user = $this->request->user();
        // An account made in this very request does not hold the database defaults yet: it has chosen nothing.
        if (! $user instanceof User || ! isset($user->getAttributes()['ui_chosen'])) {
            return null;
        }

        return in_array($column, $user->ui_chosen, true) ? $user->getAttribute($column) : null;
    }

    private function chosenFlag(string $column): ?bool
    {
        $value = $this->chosen($column);

        return $value === null ? null : (bool) $value;
    }

    private function cookieFlag(string $name): ?bool
    {
        return match ($this->request->cookie($name)) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }
}
