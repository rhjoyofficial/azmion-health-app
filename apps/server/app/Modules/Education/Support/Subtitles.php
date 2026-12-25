<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

/**
 * Reads a WebVTT file somebody made and writes a new one with the times and the plain words only (plan-WP-23 decision 24). Styles,
 * regions, notes, places on the screen, names of cues and every tag stay behind, so nothing in the file can fetch, hide or draw
 * anything in the page of a patient.
 */
final class Subtitles
{
    public const int MAX_BYTES = 512 * 1024;

    /** Three hours of a cue every two seconds; the longest film we take is far shorter. */
    public const int MAX_CUES = 5_400;

    public const string MIME = 'text/vtt';

    private const string TIME = '(?:(\d{2,}):)?([0-5]\d):([0-5]\d)\.(\d{3})';

    /** @throws VideoProblem 413 `captions_too_large`, 422 `captions_unreadable` */
    public static function rewrite(string $file): string
    {
        self::assertSize(strlen($file));
        if (! mb_check_encoding($file, 'UTF-8')) {
            throw self::unreadable();
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", preg_replace('/\A\x{FEFF}/u', '', $file) ?? ''));
        if (preg_match('/\AWEBVTT(?:[ \t]|\z)/', $lines[0]) !== 1) {
            throw self::unreadable();
        }

        $cues = [];
        $count = count($lines);
        for ($at = 1; $at < $count; $at++) {
            if (! str_contains($lines[$at], '-->')) {
                // The name of a cue, a note, a style: everything that is no cue is passed over.
                continue;
            }
            $times = self::times($lines[$at]);
            $words = [];
            for ($at++; $at < $count && $lines[$at] !== '' && ! str_contains($lines[$at], '-->'); $at++) {
                $words[] = $lines[$at];
            }
            $at--;
            $text = self::plain(implode("\n", $words));
            if ($text !== '') {
                $cues[] = "{$times}\n{$text}\n";
            }
            if (count($cues) > self::MAX_CUES) {
                throw self::unreadable();
            }
        }

        return $cues === [] ? throw self::unreadable() : "WEBVTT\n\n".implode("\n", $cues);
    }

    /** Asked before the file is read. @throws VideoProblem 413 `captions_too_large` */
    public static function assertSize(int $bytes): void
    {
        if ($bytes > self::MAX_BYTES) {
            throw VideoProblem::of('captions_too_large', 'captions');
        }
    }

    /** `00:01.000 --> 00:02.500 line:0` as `00:00:01.000 --> 00:00:02.500`. */
    private static function times(string $line): string
    {
        if (preg_match('/\A[ \t]*'.self::TIME.'[ \t]+-->[ \t]+'.self::TIME.'(?:[ \t].*)?\z/', $line, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw self::unreadable();
        }
        [$from, $to] = [self::time($m[1], $m[2], $m[3], $m[4]), self::time($m[5], $m[6], $m[7], $m[8])];

        // The hours of both have two digits or more: a longer number is a later time.
        return [strlen($from), $from] < [strlen($to), $to] ? "{$from} --> {$to}" : throw self::unreadable();
    }

    private static function time(?string $hours, ?string $minutes, ?string $seconds, ?string $thousandths): string
    {
        return ($hours ?? '00').":{$minutes}:{$seconds}.{$thousandths}";
    }

    /** The words without a tag and without signs nobody sees; what is left is written so that no player takes it for a tag. */
    private static function plain(string $words): string
    {
        $text = preg_replace('/<[^>]*(?:>|\z)/', '', $words) ?? '';
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // A tab is a blank; the two joiners make Bangla letters.
        $text = preg_replace('/(?![\n\x{200C}\x{200D}])[\p{Cc}\p{Cf}]/u', '', str_replace("\t", ' ', $text)) ?? '';
        $lines = array_filter(array_map(trim(...), explode("\n", $text)), fn (string $line): bool => $line !== '');

        return htmlspecialchars(implode("\n", $lines), ENT_NOQUOTES, 'UTF-8');
    }

    private static function unreadable(): VideoProblem
    {
        return VideoProblem::of('captions_unreadable', 'captions');
    }
}
