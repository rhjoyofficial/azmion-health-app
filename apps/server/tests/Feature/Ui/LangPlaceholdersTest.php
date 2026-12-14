<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use Illuminate\Support\Facades\File;

/*
 * One placeholder style per file kind (verifier round 1, LOW 3). The lang/json files are read by the browser's t()
 * (resources/js/kit/i18n/i18n.tsx), which fills `{word}`; the server fills the same `{word}` through
 * App\Core\Ui\Words. Laravel's `:word` replacement of __() never reaches a `{word}`, so a replacement array passed to
 * __() / trans() left the placeholder on screen (RegisterPatient's `{years}`). The PHP lang files (validation.php)
 * are filled by Laravel's validator and keep `:attribute`.
 */

/** @return array<string, string> "namespace/locale key" => value of every lang/json file */
function langPlaceholdersJsonValues(): array
{
    $values = [];
    foreach (glob(lang_path('json/*/*.json')) ?: [] as $file) {
        $where = basename(dirname($file)).'/'.basename($file, '.json');
        foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) as $key => $value) {
            $values["{$where} {$key}"] = (string) $value;
        }
    }

    return $values;
}

it('no lang/json value uses a Laravel :word placeholder (the browser fills {word} only)', function (): void {
    $found = array_filter(langPlaceholdersJsonValues(), fn (string $value): bool => preg_match('/(?<![\w:\/]):[A-Za-z_]+/', $value) === 1);

    expect(langPlaceholdersJsonValues())->not->toBe([])
        ->and($found)->toBe([]);
});

it('no PHP lang file uses a {word} placeholder (Laravel fills :word there)', function (): void {
    $found = [];
    foreach (File::allFiles(lang_path()) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/\{\w+\}/', $file->getContents()) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect($found)->toBe([]);
});

it('no app code passes a replacement array to __() or trans(): {word} texts are filled by Words', function (): void {
    $found = [];
    foreach (File::allFiles(app_path()) as $file) {
        if (preg_match_all('/\b(?:__|trans|trans_choice|Lang::get)\(\s*([\'"])[^\'"]+\1\s*,\s*(?:\[|\$)/', $file->getContents(), $calls) > 0) {
            $found[$file->getRelativePathname()] = $calls[0];
        }
    }

    expect($found)->toBe([]);
});

it('Words fills {word} like the browser t(): every value, numbers as written, an unknown placeholder kept', function (): void {
    app()->setLocale('en');

    expect(Words::get('auth_errors.too_young', ['years' => 16]))
        ->toBe('You must be at least 16 years old. A parent or guardian can add you as a family member.')
        ->and(Words::get('auth_errors.too_young'))->toContain('{years}')
        ->and(Words::get('auth.phone.old_code', ['phone' => '*******678', 'other' => 'x']))->toBe('Code sent to your current number *******678')
        ->and(Words::get('no.such_key'))->toBe('no.such_key');
});
