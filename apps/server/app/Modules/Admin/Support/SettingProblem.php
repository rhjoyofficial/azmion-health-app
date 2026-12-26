<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingType;
use App\Core\Ui\Words;

/**
 * What the settings service says about a value ("booking.hold_minutes must be at least 3") in the words of the settings page. The
 * common refusals have words of their own; any other sentence keeps its text, with the names of the settings in place of their keys.
 */
final class SettingProblem
{
    public static function words(SettingDefinition $setting, string $problem): string
    {
        $bare = str_starts_with($problem, "{$setting->key} ") ? substr($problem, strlen($setting->key) + 1) : $problem;
        if ($bare === 'must be a whole number') {
            return Words::get('admin_settings.error.whole_number');
        }
        if (preg_match('/^must be at (least|most) (\d+)(?: \(100%\))?$/', $bare, $found) === 1) {
            return Words::get("admin_settings.error.at_{$found[1]}", ['n' => self::shown($setting, (int) $found[2])]);
        }

        return (string) preg_replace_callback('/\b[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+\b/', function (array $key): string {
            $name = "settings_catalogue.{$key[0]}.label";
            $label = Words::get($name);

            return $label === $name ? $key[0] : $label;
        }, $problem);
    }

    /** A limit as the box of the page takes it: basis points are typed as a percent. */
    private static function shown(SettingDefinition $setting, int $limit): string
    {
        return $setting->type === SettingType::Bp
            ? ($limit % 100 === 0 ? (string) intdiv($limit, 100) : number_format($limit / 100, 2, '.', '')).'%'
            : (string) $limit;
    }
}
