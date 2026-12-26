<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Http\PublicUrl;
use App\Core\Settings\Checks\BrandLogoFile;
use App\Core\Settings\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one reader of the brand (CR-12, FR-ADM-09; plan-WP-06 decisions 8 to 13, R3, R13): name, Bangla
 * name, logo and colour tokens from the `brand.*` settings, read on every page load (no rebuild for a
 * brand change). Handed to the page twice: as a <style id="brand-theme"> in the Blade head (first paint)
 * and as the shared prop `brand` (client-side visits). The style only targets `:root:not(.dark)`:
 * brand settings define Light, Night keeps the design values (open question 2).
 */
final class BrandTheme
{
    public const string DEFAULT_NAME_EN = 'Dorodi';

    /** CR-16 (Joy, 13 Dec). */
    public const string DEFAULT_NAME_BN = 'দরদী';

    public const string DEFAULT_LOGO = '/brand/dorodi-mark-full-colour.svg';

    /**
     * @param  array<string, string>  $cssVars
     */
    private function __construct(
        public readonly string $nameEn,
        public readonly string $nameBn,
        public readonly string $logoUrl,
        public readonly array $cssVars,
        private readonly string $version,
    ) {}

    /** The brand in force for this request (gallery override first), read once per request. */
    public static function for(Request $request): self
    {
        $existing = $request->attributes->get(self::class);
        if ($existing instanceof self) {
            return $existing;
        }

        $settings = app(UiSettings::class);
        $isName = fn (mixed $v): bool => is_string($v) && mb_strlen($v) >= 2 && mb_strlen($v) <= 40;

        $nameEn = $settings->get('brand.name_en', self::DEFAULT_NAME_EN, $isName);
        // An empty Bangla name is a real admin choice (spec/08: Bangla screens then show the English name).
        $nameBn = $settings->get('brand.name_bn', self::DEFAULT_NAME_BN, fn (mixed $v): bool => $v === '' || $isName($v));
        // A null logo is the bundled mark; an uploaded logo is a link to GET /brand/logo/{id} (plan-WP-09 decision
        // 28) while its file is a live brand PNG; anything else keeps the bundled mark.
        $logoFile = $settings->get('brand.logo_file', null, fn (mixed $v): bool => $v === null || is_string($v));

        $override = UiOverrides::of($request)?->brandTokens;
        $stored = $override ?? $settings->get('brand.colour_tokens', BrandTokens::DESIGN, fn (mixed $v): bool => is_array($v));
        $tokens = BrandTokens::fromSetting($stored)->safe();
        if ($tokens->problems() !== []) {
            Log::warning('ui: brand colour tokens partly refused: '.implode('; ', $tokens->problems()));
        }

        // plan-WP-09 decision 26: the stored brand version (the number of brand changes in force); a gallery
        // override of the colours adds its own mark so a client never keeps the real brand for the preview.
        try {
            $version = (string) app(SettingsService::class)->brandVersion();
            $logoUrl = self::logoUrl($logoFile);
        } catch (Throwable) {
            // The database is gone or broken (for example while an error page renders): design defaults, as UiSettings.
            Log::warning('ui: the brand version or logo could not be read, defaults used');
            $version = '0';
            $logoUrl = null;
        }
        if ($override !== null) {
            $version .= '-'.substr(hash('sha256', json_encode($tokens->values(), JSON_THROW_ON_ERROR)), 0, 8);
        }

        $brand = new self(
            is_string($nameEn) ? $nameEn : self::DEFAULT_NAME_EN,
            is_string($nameBn) ? $nameBn : self::DEFAULT_NAME_BN,
            $logoUrl ?? self::DEFAULT_LOGO,
            $tokens->cssVariables(),
            $version,
        );
        $request->attributes->set(self::class, $brand);

        return $brand;
    }

    /** The brand this request has read already, else the design defaults: nothing is asked (UiPreferences::fromRequestAlone). */
    public static function fromRequestAlone(Request $request): self
    {
        $existing = $request->attributes->get(self::class);
        if ($existing instanceof self) {
            return $existing;
        }

        $brand = new self(self::DEFAULT_NAME_EN, self::DEFAULT_NAME_BN, self::DEFAULT_LOGO, BrandTokens::fromSetting(BrandTokens::DESIGN)->safe()->cssVariables(), '0');
        $request->attributes->set(self::class, $brand);

        return $brand;
    }

    /** Brand name for a language; an empty Bangla name shows the English one. */
    public function name(string $locale): string
    {
        return $locale === 'bn' && $this->nameBn !== '' ? $this->nameBn : $this->nameEn;
    }

    /**
     * The `brand` shared prop.
     *
     * @return array{name_en: string, name_bn: string, name: string, logo_url: string, css_vars: array<string, string>, version: string}
     */
    public function toProp(string $locale): array
    {
        return [
            'name_en' => $this->nameEn,
            'name_bn' => $this->nameBn,
            'name' => $this->name($locale),
            'logo_url' => $this->logoUrl,
            'css_vars' => $this->cssVars,
            'version' => $this->version(),
        ];
    }

    /** Text of <style id="brand-theme">: fixed variable names and checked #RRGGBB values only. */
    public function style(): string
    {
        $lines = [':root:not(.dark) {'];
        foreach ($this->cssVars as $name => $value) {
            $lines[] = "    {$name}: {$value};";
        }
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /** The stored brand_version (plan-WP-09 decision 26), as text. */
    public function version(): string
    {
        return $this->version;
    }

    /** The public link of an uploaded logo, or null when $fileId is not a live brand PNG (the bundled mark then). */
    public static function logoUrl(mixed $fileId): ?string
    {
        if (! is_string($fileId) || ! BrandLogoFile::isLive($fileId)) {
            return null;
        }

        return PublicUrl::to('/brand/logo/'.strtolower($fileId));
    }
}
