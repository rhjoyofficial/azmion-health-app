<?php

declare(strict_types=1);

namespace App\Core\Settings\Warnings;

use App\Core\Notify\LongestText;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateStatus;
use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;

/**
 * plan-WP-15 decision 5: our name stands in every SMS, so a longer one can make two SMS of a text. All published texts are counted
 * with the new name, and the dialog names those that cost more than today. It never refuses: the messages go on, in two parts.
 */
final class BrandNameSmsParts implements ConfirmWarning
{
    private const array LOCALES = ['brand.name_bn' => 'bn', 'brand.name_en' => 'en'];

    public function __construct(private readonly LongestText $longest) {}

    public function keys(): array
    {
        return array_keys(self::LOCALES);
    }

    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array
    {
        // Without a Bangla name the Bangla texts carry the English one (BrandTheme::name).
        $english = (string) $settings->fresh('brand.name_en');
        $today = self::orElse($settings->fresh($key), $english);
        $value = self::orElse($value, $english);
        if ($value === $today) {
            return [];
        }
        $more = [];
        $texts = NotificationTemplate::query()->where('channel', NotifyChannel::Sms->value)->where('locale', self::LOCALES[$key])
            ->where('status', TemplateStatus::Published->value)->orderBy('key')->get(['key', 'body']);
        foreach ($texts as $text) {
            $parts = $this->longest->parts($text->body, $value);
            if ($parts > $this->longest->parts($text->body, $today)) {
                $more[] = "{$text->key} ({$parts})";
            }
        }

        return $more === [] ? [] : [new WarningText('admin_settings.warning.brand_sms_parts', ['count' => count($more), 'list' => implode(', ', $more)])];
    }

    private static function orElse(mixed $name, string $english): string
    {
        return is_string($name) && trim($name) !== '' ? $name : $english;
    }
}
