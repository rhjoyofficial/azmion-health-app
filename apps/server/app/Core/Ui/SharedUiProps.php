<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Sample\SampleMode;
use App\Core\Settings\UnknownSetting;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
            // Starter pages read `name` and `sidebarOpen` until WP-07 / WP-09 retire them (R2).
            'name' => fn (): string => BrandTheme::for($request)->name(UiPreferences::for($request)->locale()),
            'sidebarOpen' => fn (): bool => UiPreferences::for($request)->sidebar() === 'expanded',
            'brand' => fn (): array => BrandTheme::for($request)->toProp(UiPreferences::for($request)->locale()),
            'prefs' => fn (): array => UiPreferences::for($request)->toArray(),
            'auth' => fn (): array => [
                'user' => self::user($request->user()),
                // Filled by WP-07; the sidebar hides nodes by it (display only, the server authorises).
                'permissions' => [],
            ],
            'sampleMode' => fn (): bool => self::sampleMode(),
            'sidebar' => fn (): string => UiPreferences::for($request)->sidebar(),
        ];
    }

    /**
     * What the Blade root view needs, from the same request-scoped reads as the props.
     *
     * @return array{locale: string, theme: string, large_text: bool, title: string, brand_style: string}
     */
    public static function forView(Request $request): array
    {
        $preferences = UiPreferences::for($request);
        $brand = BrandTheme::for($request);

        return [
            'locale' => $preferences->locale(),
            'theme' => $preferences->theme(),
            'large_text' => $preferences->largeText(),
            'title' => $brand->name($preferences->locale()),
            'brand_style' => $brand->style(),
        ];
    }

    /** @return array{id: string, name: string|null, email: string|null, email_verified_at: string|null, account_kind: string}|null */
    private static function user(mixed $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'account_kind' => $user->account_kind,
        ];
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
