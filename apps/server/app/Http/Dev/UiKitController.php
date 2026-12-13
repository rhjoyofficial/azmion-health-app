<?php

declare(strict_types=1);

namespace App\Http\Dev;

use App\Core\Ui\UiOverrides;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The UI kit gallery (plan-WP-06 decision 29). Query switches, each allow-listed: lang=bn|en,
 * theme=light|night, digits=latin|bangla, large=1, low=1, brand=alt (an alternative token set run
 * through the real BrandTokens checks, CR-12 end to end) and, on layout pages,
 * state=filled|empty|loading|error|partial|offline.
 */
final class UiKitController
{
    public const array LAYOUTS = ['website', 'patient', 'console', 'admin', 'lite'];

    public const array STATES = ['filled', 'empty', 'loading', 'error', 'partial', 'offline'];

    /** The alternative brand of the gallery switch: a purple primary, the rest from the design. */
    public const array ALT_BRAND = ['primary' => '#6B3FA0'];

    public function index(Request $request): Response
    {
        $this->applySwitches($request);

        return Inertia::render('dev/ui-kit', ['switches' => $this->switches($request)]);
    }

    public function layout(Request $request, string $layout): Response
    {
        $this->applySwitches($request);
        $state = $request->query('state');

        return Inertia::render("dev/ui-kit/layouts/{$layout}", [
            'switches' => $this->switches($request),
            'state' => in_array($state, self::STATES, true) ? $state : 'filled',
        ]);
    }

    private function applySwitches(Request $request): void
    {
        abort_unless(DevRoutes::enabled(), 404);

        $lang = $request->query('lang');
        $digits = $request->query('digits');
        $theme = $request->query('theme');

        UiOverrides::apply($request, new UiOverrides(
            locale: in_array($lang, ['bn', 'en'], true) ? $lang : null,
            digits: in_array($digits, ['latin', 'bangla'], true) ? $digits : null,
            theme: match ($theme) {
                'night' => 'dark',
                'light' => 'light',
                default => null,
            },
            largeText: $request->query('large') === '1' ? true : null,
            lowData: $request->query('low') === '1' ? true : null,
            brandTokens: $request->query('brand') === 'alt' ? self::ALT_BRAND : null,
        ));
    }

    /** @return array<string, string|null> the raw switch values the gallery echoes in its links */
    private function switches(Request $request): array
    {
        $switches = [];
        foreach (['lang', 'theme', 'digits', 'large', 'low', 'brand'] as $key) {
            $value = $request->query($key);
            $switches[$key] = is_string($value) && preg_match('/\A[a-z0-9]{1,10}\z/', $value) === 1 ? $value : null;
        }

        return $switches;
    }
}
