<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 "both languages filled": the Bangla and the English text are both non-blank, and nothing else is held. */
final class BilingualTextFilled implements CrossSettingCheck
{
    private const array LANGUAGES = ['bn', 'en'];

    public function keys(): array
    {
        return ['coverage.outside_text', 'ai.helper.rule_text', 'videos.disclaimer_text'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }

        foreach (array_keys($value) as $language) {
            if (! in_array($language, self::LANGUAGES, true)) {
                return "holds {$language}; only bn and en";
            }
        }
        foreach (self::LANGUAGES as $language) {
            $text = $value[$language] ?? null;
            if (! is_string($text) || trim($text) === '') {
                return "needs the {$language} text filled (both languages)";
            }
        }

        return null;
    }
}
