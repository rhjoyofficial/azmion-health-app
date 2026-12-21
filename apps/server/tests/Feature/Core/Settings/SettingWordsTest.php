<?php

declare(strict_types=1);

/*
 * The words of the settings editor (plan-WP-09 decision 7, D-1h): every definition of the catalogue has a label and a
 * description in both languages, every group of the list has a name, and the warnings and toasts of decisions 8 and
 * 11 exist in both. Counted against database/data/settings-catalogue.php, never a typed number, so a key added later
 * without its words fails here.
 */

/** @return array<string, string> */
function settingWordsFile(string $folder, string $locale): array
{
    /** @var array<string, string> $words */
    $words = json_decode((string) file_get_contents(lang_path("json/{$folder}/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

    return $words;
}

it('gives every catalogue definition a label and a description in English and Bangla', function (string $locale): void {
    $words = settingWordsFile('settings_catalogue', $locale);
    $missing = [];
    foreach (require database_path('data/settings-catalogue.php') as $row) {
        foreach (['label', 'description'] as $part) {
            $text = $words["settings_catalogue.{$row['key']}.{$part}"] ?? '';
            if (trim($text) === '') {
                $missing[] = "{$row['key']}.{$part}";
            }
        }
    }

    expect($missing)->toBe([]);
})->with(['en', 'bn']);

it('writes the Bangla words in Bangla, not a copy of the English', function (): void {
    $en = settingWordsFile('settings_catalogue', 'en');
    $bn = settingWordsFile('settings_catalogue', 'bn');
    $copied = array_keys(array_filter($bn, fn (string $text, string $key): bool => ($en[$key] ?? null) === $text
        && preg_match('/\p{Bengali}/u', $text) !== 1, ARRAY_FILTER_USE_BOTH));

    expect($copied)->toBe([]);
});

it('names every group of the settings list in both languages', function (string $locale): void {
    $words = settingWordsFile('settings_catalogue', $locale);
    $groups = array_unique(array_map(fn (array $row): string => explode('.', $row['key'])[0], require database_path('data/settings-catalogue.php')));
    $missing = array_values(array_filter($groups, fn (string $group): bool => trim($words["settings_catalogue.group.{$group}"] ?? '') === ''));

    expect($missing)->toBe([]);
})->with(['en', 'bn']);

it('has the warning and toast words of the editor in both languages', function (string $locale): void {
    $words = settingWordsFile('admin_settings', $locale);

    expect($words)->toHaveKeys([
        'admin_settings.warning.instant_queue_refund',
        'admin_settings.warning.token_value',
        'admin_settings.warning.sign_in_stricter',
        'admin_settings.toast.saved',
        'admin_settings.toast.scheduled',
        'admin_settings.toast.cleared',
        'admin_settings.toast.cancelled',
        'admin_settings.system_actor',
    ]);
})->with(['en', 'bn']);
