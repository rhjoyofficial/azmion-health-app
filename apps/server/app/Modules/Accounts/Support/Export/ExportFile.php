<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

use App\Core\DataRights\ExportBundle;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The texts of one "my data" export (plan-WP-08 decision 30), made from what the sections put into the bundle:
 * data.json (a FHIR R4-shaped Bundle of type collection), summary.html (the same data as one self-contained page in
 * the person's language, no script, no outside address, every value escaped), the frozen consent texts and README.txt.
 * The words come from `lang/json/accounts_export`, read in the person's language whatever the language of the worker.
 *
 * A section gives `['resources' => list of FHIR R4-shaped arrays, 'lines' => list of ['label' => word, 'parts' => list of
 * strings (data) and ['word' => name] (a word of the export)], 'files' => ['folder/name.txt' => text]]`, each of the three optional (SectionPart::toArray() makes it).
 * Anything else makes the build FAIL: an export never leaves something out and calls itself complete. The stored files a
 * section names (ExportBundle::addFile) are checked by CarriedFiles and go into the zip after these texts.
 */
final class ExportFile
{
    /**
     * @return array{texts: array<string, string>, bundle: array<string, mixed>, resources: int} the texts by name, in their order in the zip
     *
     * @throws RuntimeException when a section gave something this file does not write
     */
    public static function build(Person $person, ExportBundle $given, CarbonImmutable $at): array
    {
        self::assertWritable($given);
        $sections = $given->sections();
        $locale = $person->preferred_language === 'en' ? 'en' : 'bn';
        ksort($sections);
        // accounts.profile goes first: a reader of data.json meets the Patient before what points at it.
        if (isset($sections['accounts.profile'])) {
            $sections = ['accounts.profile' => $sections['accounts.profile']] + $sections;
        }

        $entries = [];
        $files = [];
        foreach ($sections as $part) {
            foreach (is_array($part['resources'] ?? null) ? $part['resources'] : [] as $resource) {
                $entries[] = ['resource' => $resource];
            }
            foreach (is_array($part['files'] ?? null) ? $part['files'] : [] as $name => $text) {
                $files[(string) $name] = (string) $text;
            }
        }
        $bundle = ['resourceType' => 'Bundle', 'type' => 'collection', 'timestamp' => $at->utc()->toIso8601ZuluString(), 'entry' => $entries];

        ksort($files);
        $texts = [
            'README.txt' => self::word($locale, 'readme')."\n",
            'data.json' => json_encode($bundle, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
            'summary.html' => self::page($person, $sections, $at, $locale),
            ...$files,
        ];

        return ['texts' => $texts, 'bundle' => $bundle, 'resources' => count($entries)];
    }

    /** Names the section and the part, never a value: the message goes to the log of the failed job. */
    private static function assertWritable(ExportBundle $given): void
    {
        $refuse = static fn (string $section, string $what): RuntimeException => new RuntimeException("the export cannot write what {$section} gave: {$what}");
        $names = ['readme.txt', 'data.json', 'summary.html'];
        foreach ($given->sections() as $section => $part) {
            $unknown = array_diff(array_keys($part), ['resources', 'lines', 'files']);
            if ($unknown !== []) {
                throw $refuse($section, 'unknown '.implode(', ', $unknown));
            }
            $resources = $part['resources'] ?? [];
            if (! is_array($resources) || ! array_is_list($resources) || array_filter($resources, is_array(...)) !== $resources) {
                throw $refuse($section, 'resources');
            }
            $lines = $part['lines'] ?? [];
            if (! is_array($lines) || ! array_is_list($lines) || array_filter($lines, self::isLine(...)) !== $lines) {
                throw $refuse($section, 'lines');
            }
            $files = $part['files'] ?? [];
            if (! is_array($files)) {
                throw $refuse($section, 'files');
            }
            foreach ($files as $name => $text) {
                // A name used twice would lose one of the two texts.
                if (! is_string($name) || $name === '' || ! is_string($text) || in_array(strtolower($name), $names, true)) {
                    throw $refuse($section, 'files');
                }
                $names[] = strtolower($name);
            }
        }
        foreach ($given->files() as $file) {
            if (in_array(strtolower($file['name']), $names, true)) {
                throw $refuse($file['section'], 'stored files with the name of a text');
            }
        }
    }

    private static function isLine(mixed $line): bool
    {
        return is_array($line) && array_diff(array_keys($line), ['label', 'parts']) === [] && is_string($line['label'] ?? null)
            && is_array($line['parts'] ?? null) && array_filter($line['parts'], fn (mixed $part): bool => is_string($part) || self::isWord($part)) === $line['parts'];
    }

    /** @phpstan-assert-if-true array{word: string} $part */
    private static function isWord(mixed $part): bool
    {
        return is_array($part) && array_keys($part) === ['word'] && is_string($part['word']) && $part['word'] !== '';
    }

    /** @param  array<string, array<array-key, mixed>>  $sections */
    private static function page(Person $person, array $sections, CarbonImmutable $at, string $locale): string
    {
        $title = self::escape(self::word($locale, 'title'));
        $made = self::escape(self::word($locale, 'made_on', ['date' => DhakaTime::toDhaka($at)->format('Y-m-d'), 'name' => $person->display_name]));
        $html = "<!doctype html>\n<html lang=\"{$locale}\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            ."<title>{$title}</title>\n<style>body{font-family:sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem;line-height:1.5;color:#1c1c1c}"
            .'h2{margin-top:2rem;border-bottom:1px solid #999}dt{font-weight:600;margin-top:.5rem}dd{margin:0}'
            ."</style>\n</head>\n<body>\n<h1>{$title}</h1>\n<p>{$made}</p>\n";

        foreach ($sections as $key => $part) {
            $html .= '<section>'."\n".'<h2>'.self::escape(self::word($locale, 'section.'.str_replace('.', '_', $key)))."</h2>\n";
            $lines = is_array($part['lines'] ?? null) ? $part['lines'] : [];
            if ($lines === []) {
                $html .= '<p>'.self::escape(self::word($locale, 'empty'))."</p>\n";
            } else {
                $html .= "<dl>\n";
                foreach ($lines as $line) {
                    $parts = array_map(fn (mixed $one): string => self::part($locale, $one), is_array($line['parts'] ?? null) ? $line['parts'] : []);
                    $html .= '<dt>'.self::escape(self::word($locale, 'label.'.($line['label'] ?? ''))).'</dt><dd>'.self::escape(implode(' · ', $parts))."</dd>\n";
                }
                $html .= "</dl>\n";
            }
            $html .= "</section>\n";
        }

        return $html."</body>\n</html>\n";
    }

    /** A part of a line: a word of this export, or the person's own data as it is. */
    private static function part(string $locale, mixed $part): string
    {
        if (! self::isWord($part)) {
            return is_string($part) ? $part : '';
        }
        $name = $part['word'];
        $key = 'accounts_export.value.'.$name;
        $word = __($key, [], $locale);

        // A value this export has no word for yet (a new status or scope) is shown as it is stored, never as a key.
        return is_string($word) && $word !== $key ? $word : (string) substr((string) strrchr('.'.$name, '.'), 1);
    }

    /** @param  array<string, string>  $values */
    private static function word(string $locale, string $name, array $values = []): string
    {
        $key = 'accounts_export.'.$name;
        $word = __($key, [], $locale);
        $word = is_string($word) && $word !== $key ? $word : (string) substr((string) strrchr('.'.$name, '.'), 1);

        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $match): string => array_key_exists($match[1], $values) ? $values[$match[1]] : $match[0],
            $word,
        );
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
