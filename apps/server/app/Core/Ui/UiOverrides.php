<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Http\Request;

/**
 * Request-scoped switches that only the dev UI kit gallery sets (plan-WP-06 R9): language, digits,
 * theme, large text, low data and an alternative brand token set. The shared props and the Blade
 * brand style read them at response time, so a gallery switch reaches both. Nothing else sets them.
 */
final class UiOverrides
{
    /**
     * @param  array<string, string>|null  $brandTokens  run through the real BrandTokens checks
     */
    public function __construct(
        public readonly ?string $locale = null,
        public readonly ?string $digits = null,
        public readonly ?string $theme = null,
        public readonly ?bool $largeText = null,
        public readonly ?bool $lowData = null,
        public readonly ?array $brandTokens = null,
    ) {}

    public static function of(Request $request): ?self
    {
        $overrides = $request->attributes->get(self::class);

        return $overrides instanceof self ? $overrides : null;
    }

    /** Stores the switches on the request and forgets the preferences and brand read before them. */
    public static function apply(Request $request, self $overrides): void
    {
        $request->attributes->set(self::class, $overrides);
        $request->attributes->remove(UiPreferences::class);
        $request->attributes->remove(BrandTheme::class);
        app()->setLocale(UiPreferences::for($request)->locale());
    }
}
