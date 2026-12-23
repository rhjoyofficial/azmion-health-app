<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 "both languages filled": the Bangla and the English text are both non-blank, and nothing else is held. The health
 * note of the public website is also short and on one line (plan-WP-10 decision 36): it stands under every health text.
 */
final class BilingualTextFilled implements CrossSettingCheck
{
    private const array LANGUAGES = ['bn', 'en'];

    /** Key => the most characters in one language; such a text holds no control character either. */
    private const array ONE_LINE = ['site.health_note_text' => 300];

    public function keys(): array
    {
        return ['coverage.outside_text', 'ai.helper.rule_text', 'videos.disclaimer_text', 'site.health_note_text'];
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
            $most = self::ONE_LINE[$key] ?? null;
            if ($most !== null && (mb_strlen($text) > $most || preg_match('/\p{Cc}/u', $text) !== 0)) {
                return "needs a {$language} text of at most {$most} characters on one line";
            }
        }

        return null;
    }
}
