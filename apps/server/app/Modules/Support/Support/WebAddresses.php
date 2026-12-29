<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Http\PublicUrl;
use Normalizer;

/**
 * What in a text is an address of the web, as an eye or a phone reads it, and is it one of ours (plan-WP-15 decisions 5, 10 and 21)?
 * One place for the texts of the messages and for what our people write, so the two cannot differ.
 *
 * It looks at a copy: signs nobody sees are taken out of it (among them the joiners that Bangla needs in the text itself), wide letters
 * become plain ones, and the dots of other scripts become our dot, as a browser does it. The text stays as it was typed.
 */
final class WebAddresses
{
    /** A scheme, "www.", a word with a dot and letters after it, or the four numbers of a server. */
    private const string ADDRESS = '~://|\bwww\.|[\p{L}\p{M}\p{N}]\.[\p{L}\p{M}]{2,}|(?<![0-9.])(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?![0-9.]*[0-9])~iu';

    /** Besides the format signs: a joiner, variation signs and blanks that are letters. */
    private const string UNSEEN = '/[\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x00-\x08\x0E-\x1F\x7F]+/u';

    public static function any(string $text): bool
    {
        return self::standsIn(self::plain($text));
    }

    /** An address in it that does not lead to a page of ours: another scheme, name or port, or one that hides in or behind ours. */
    public static function foreign(string $text): bool
    {
        $words = preg_split('/\s+/u', self::plain($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_any($words, fn (string $word): bool => self::standsIn($word) && ! self::isOurs($word));
    }

    /** Whatever stands glued to an address of ours is looked at for itself. */
    private static function isOurs(string $word): bool
    {
        // The blank in front keeps what stands before the first address in a part of its own.
        $parts = preg_split('~(?=https?://)~iu', ' '.$word) ?: [$word];

        return ! self::standsIn($parts[0]) && array_all(array_slice($parts, 1), self::leadsToUs(...));
    }

    private static function leadsToUs(string $address): bool
    {
        // The full stop, the bracket or the danda after it belongs to the sentence.
        $address = (string) preg_replace('~(?:(?!/)[\p{P}\p{S}])+\z~u', '', $address);
        if (preg_match('~\A(https?)://([^/?#\\\\]*)(.*)\z~isu', $address, $part) !== 1) {
            return false;
        }

        return self::door($part[1], $part[2]) === self::ourDoor() && ! self::standsIn($part[3]) && ! self::standsIn(self::plain(rawurldecode($part[3])));
    }

    /** Scheme, name and port. A login before the name ("ours@theirs") makes it another name. */
    private static function door(string $scheme, string $name): string
    {
        $scheme = strtolower($scheme);
        $name = mb_strtolower($name);

        return $scheme.'://'.(preg_match('/:[0-9]*\z/', $name) === 1 ? $name : $name.($scheme === 'https' ? ':443' : ':80'));
    }

    private static function ourDoor(): string
    {
        // base() is always scheme://name[:port], a path behind it at most.
        [$scheme, $rest] = explode('://', PublicUrl::base(), 2);

        return self::door($scheme, explode('/', $rest, 2)[0]);
    }

    /** What cannot be read counts as an address: better one refusal too many. */
    private static function standsIn(string $plain): bool
    {
        return preg_match(self::ADDRESS, $plain) !== 0;
    }

    private static function plain(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace(self::UNSEEN, '', $text);
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;

        return str_replace(["\u{3002}", "\u{FF61}"], '.', $text);
    }
}
