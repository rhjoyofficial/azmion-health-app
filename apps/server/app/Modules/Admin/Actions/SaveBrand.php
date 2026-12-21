<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Http\StaleWrite;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\BrandTokens;
use App\Core\Ui\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One brand save on AD-38 (plan-WP-09 decisions 25 to 27): every changed `brand.*` key goes through
 * SettingsService::set() inside ONE transaction, with one reason. The settings write lock is taken first, then the
 * brand version the page showed is compared with the one in force (a different one is stale_write), so two saves
 * from two pages never both pass. Colours are checked on all seven pairs of decision 12 (check 14 covers five); a key
 * refused inside the save rolls the whole save back and is answered on its form field.
 */
final class SaveBrand
{
    /** Setting key => form field (the AD-38 form and its errors). */
    public const array FIELDS = [
        'brand.name_en' => 'nameEn',
        'brand.name_bn' => 'nameBn',
        'brand.logo_file' => 'logoFileId',
        'brand.colour_tokens' => 'colourTokens',
        'brand.support_phone' => 'supportPhone',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  array{name_en: string, name_bn: string, logo_file: ?string, colour_tokens: array<string, string>, support_phone: string}  $values
     * @return int the number of keys written (0: nothing changed, nothing written)
     *
     * @throws StaleWrite the brand changed since the page was read
     * @throws ValidationException a value the settings refuse, or a colour pair below 4.5:1
     */
    public function handle(array $values, int $brandVersion, string $reason): int
    {
        $wanted = [
            'brand.name_en' => $values['name_en'],
            'brand.name_bn' => $values['name_bn'],
            'brand.logo_file' => $values['logo_file'] === null ? null : strtolower($values['logo_file']),
            'brand.colour_tokens' => BrandTokens::fromSetting($values['colour_tokens'])->values(),
            'brand.support_phone' => $values['support_phone'],
        ];

        return DB::transaction(function () use ($wanted, $brandVersion, $reason): int {
            // The same advisory lock every settings write takes (set() takes it again: it is re-entrant).
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [SettingsService::WRITE_LOCK]);
            if ($this->settings->brandVersion() !== $brandVersion) {
                throw new StaleWrite;
            }

            $changed = [];
            foreach ($wanted as $key => $value) {
                if ($this->current($key) !== $value) {
                    $changed[$key] = $value;
                }
            }

            if (isset($changed['brand.colour_tokens'])) {
                $failing = BrandTokens::fromSetting($changed['brand.colour_tokens'])->failingPairs();
                if ($failing !== []) {
                    throw ValidationException::withMessages([
                        'colourTokens' => [Words::get('admin_brand.error.contrast', ['pairs' => implode(', ', $failing)])],
                    ]);
                }
            }

            foreach ($changed as $key => $value) {
                try {
                    $this->settings->set($key, $value, SettingScope::global(), $reason);
                } catch (InvalidSettingValue $refused) {
                    throw ValidationException::withMessages([self::FIELDS[$key] => [self::words($key, $refused)]]);
                }
            }

            return count($changed);
        }, 2);
    }

    /** The committed value in force now, in the shape the form sends (colours as the full set of seven). */
    private function current(string $key): mixed
    {
        $value = $this->settings->fresh($key);

        return match ($key) {
            'brand.colour_tokens' => BrandTokens::fromSetting($value)->values(),
            'brand.logo_file' => is_string($value) ? strtolower($value) : null,
            default => $value,
        };
    }

    private static function words(string $key, InvalidSettingValue $refused): string
    {
        return match ($key) {
            'brand.support_phone' => Words::get('admin_brand.error.phone'),
            'brand.logo_file' => Words::get('admin_brand.logo.not_saved'),
            default => Words::get('admin_brand.error.refused', ['problem' => trim(substr($refused->getMessage(), strlen($key)))]),
        };
    }
}
