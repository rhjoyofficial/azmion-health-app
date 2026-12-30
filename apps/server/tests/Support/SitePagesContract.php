<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The props contract of the public website (types/site-pages.d.ts and types/site-videos.d.ts), keys and values
 * (plan-WP-10 decision 39, lead decisions T4 and T6). The keys are read by PagesContract. What it cannot see is held
 * here: each block of a text against the type SiteBlockTypes names for it, and every value against its written type,
 * with the days and moments in their one form. A type this class does not know is an error, never a silent pass.
 */
final class SitePagesContract
{
    /** The page types first, then the files they import types from. */
    private const array FILES = ['types/site-pages.d.ts', 'types/site-videos.d.ts', 'types/ui-kit.ts', 'kit/display/doctor-card.tsx'];

    /** Where the closed lists of words behind the preferences are written. */
    private const array WORD_FILES = ['types/ui-kit.ts', 'kit/i18n/format.ts', 'types/site-pages.d.ts'];

    /** The video pages have a types file of their own, without a list of components. */
    private const array VIDEO_PAGES = ['website/videos' => 'SiteVideosPageProps', 'website/video' => 'SiteVideoPageProps'];

    /** Decision 5: these five and no other stand beside the props of a page. */
    private const array SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode'];

    private const array DAYS = ['publishedOn', 'availableFrom', 'first', 'last'];

    private const array MOMENTS = ['nextFreeAt', 'expiresAt'];

    private static ?PagesContract $reader = null;

    /** @return array<string, string> component name => page type name */
    public static function components(): array
    {
        return [...array_map(fn (array $member): string => $member[1], self::reader()->membersOf('SitePageComponents')), ...self::VIDEO_PAGES];
    }

    /**
     * Every problem of the props of a whole page, the shared ones too, one line each.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    public static function problems(string $component, array $props): array
    {
        $shared = array_flip(self::SHARED);

        return [
            ...self::typeProblems(self::components()[$component], array_diff_key($props, $shared)),
            ...self::typeProblems('SiteSharedProps', array_intersect_key($props, $shared)),
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<string>
     */
    private static function typeProblems(string $typeName, array $value): array
    {
        $problems = self::reader()->mismatches($typeName, $value);
        foreach (self::reader()->leaves($typeName, $value) as [$path, $parts, $leaf]) {
            if ($parts === ['SiteBlock']) {
                $problems = [...$problems, ...array_map(fn (string $problem): string => "{$path}: {$problem}", self::blockProblems($leaf))];
            } elseif (! self::fits($parts, $leaf)) {
                $problems[] = "{$path}: ".json_encode($leaf).' is no '.implode(' | ', $parts);
            } elseif (! self::hasItsForm($path, $leaf)) {
                $problems[] = "{$path}: ".json_encode($leaf).' is not in the form of a day or a moment';
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function blockProblems(mixed $block): array
    {
        $types = self::reader()->membersOf('SiteBlockTypes');
        $name = is_array($block) ? ($block['type'] ?? null) : null;

        return is_string($name) && isset($types[$name]) ? self::typeProblems($types[$name][1], $block) : ['no block of the closed set'];
    }

    /** @param  list<string>  $parts */
    private static function fits(array $parts, mixed $value): bool
    {
        foreach ($parts as $part) {
            $fits = match (true) {
                $part === 'null' => $value === null,
                $part === 'string' => is_string($value),
                $part === 'number' => is_int($value) || is_float($value),
                $part === 'boolean' => is_bool($value),
                $part === 'never' => false,
                $part === 'Record<string, never>' => $value === [],
                $part === 'Record<string, string>' => is_array($value) && array_filter($value, is_string(...)) === $value,
                preg_match("/\A'([^']*)'\z/", $part, $word) === 1 => $value === $word[1],
                preg_match('/\A\d+\z/', $part) === 1 => $value === (int) $part,
                // An object or a list, and the value is neither: the reader looks into those itself.
                self::reader()->names($part), strpbrk($part, '{[&<') !== false => false,
                default => in_array($value, self::words($part), true),
            };
            if ($fits) {
                return true;
            }
        }

        return false;
    }

    private static function hasItsForm(string $path, mixed $value): bool
    {
        $name = substr($path, (int) strrpos($path, '.') + 1);

        return ! is_string($value) || match (true) {
            in_array($name, self::DAYS, true) => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1,
            in_array($name, self::MOMENTS, true) => preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) === 1,
            default => true,
        };
    }

    /** @return list<string> the words of a named closed list such as `export type Locale = 'bn' | 'en';` */
    private static function words(string $typeName): array
    {
        foreach (self::WORD_FILES as $file) {
            $source = (string) file_get_contents(resource_path("js/{$file}"));
            if (preg_match("/export type {$typeName} =\s*((?:\|?\s*'[^']*'\s*)+);/", $source, $found) === 1) {
                preg_match_all("/'([^']*)'/", $found[1], $words);

                return $words[1];
            }
        }

        throw new RuntimeException("the website contract uses a type nobody here can hold a value against: {$typeName}");
    }

    private static function reader(): PagesContract
    {
        return self::$reader ??= new PagesContract(self::FILES);
    }
}
