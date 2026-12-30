<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingsService;

/**
 * Where a pharmacy checks a paper (plan-WP-17 decisions 31 and 33): the address in the QR and in letters beside it. An address that was
 * printed once shows the page for as long as papers are kept, under its own name; under a name that was never printed there is no page.
 */
final readonly class CheckAddress
{
    private const string KEY = 'rx.check_address';

    public function __construct(private SettingsService $settings) {}

    /** What new papers carry: "https://dorodi.example", without anything after the name. */
    public function forNewPapers(): string
    {
        // Asked past every cache: this paper is never made again.
        $set = $this->settings->fresh('rx.check_address');

        return is_string($set) && $set !== '' ? $set : self::website();
    }

    /** What the QR of this paper leads to. */
    public function ofPaper(string $base, string $code, int $version): string
    {
        return "{$base}/bn/rx/{$code}/{$version}";
    }

    /** The address of the page that was opened under this name, or null when no paper of ours ever named it. */
    public function printedAs(string $host): ?string
    {
        foreach ([self::website(), ...$this->everSet()] as $address) {
            if (parse_url($address, PHP_URL_HOST) === strtolower($host)) {
                return $address;
            }
        }

        return null;
    }

    private static function website(): string
    {
        return rtrim(config()->string('app.url'), '/');
    }

    /** @return list<string> */
    private function everSet(): array
    {
        $values = SettingChange::query()->where('key', self::KEY)->where('action', 'set')->get(['new_value'])->pluck('new_value')
            ->push($this->settings->fresh(self::KEY));

        return array_values(array_filter($values->all(), static fn (mixed $value): bool => is_string($value) && $value !== ''));
    }
}
