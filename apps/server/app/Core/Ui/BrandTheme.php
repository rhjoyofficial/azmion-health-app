<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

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
        // A null logo is the bundled mark; an uploaded file id becomes a link only in WP-09 (with its route).
        $settings->get('brand.logo_file', null, fn (mixed $v): bool => $v === null || is_string($v));

        $override = UiOverrides::of($request)?->brandTokens;
        $stored = $override ?? $settings->get('brand.colour_tokens', BrandTokens::DESIGN, fn (mixed $v): bool => is_array($v));
        $tokens = BrandTokens::fromSetting($stored)->safe();
        if ($tokens->problems() !== []) {
            Log::warning('ui: brand colour tokens partly refused: '.implode('; ', $tokens->problems()));
        }

        $brand = new self(
            is_string($nameEn) ? $nameEn : self::DEFAULT_NAME_EN,
            is_string($nameBn) ? $nameBn : self::DEFAULT_NAME_BN,
            self::DEFAULT_LOGO,
            $tokens->cssVariables(),
        );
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

    /** Changes whenever anything shown changes; WP-09 replaces it with the stored brand_version. */
    public function version(): string
    {
        return substr(hash('sha256', json_encode([$this->nameEn, $this->nameBn, $this->logoUrl, $this->cssVars], JSON_THROW_ON_ERROR)), 0, 12);
    }
}
