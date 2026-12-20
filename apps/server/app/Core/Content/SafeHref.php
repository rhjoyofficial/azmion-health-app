<?php

declare(strict_types=1);

namespace App\Core\Content;

/**
 * The one rule for a link in website content (plan-WP-09 decision 39, review R22). A link is refused unless:
 *  1. it holds no control character, no space of any kind, no line or paragraph separator and no format character
 *     (bidi controls, zero-width characters) anywhere: browsers drop tab, CR and LF before they parse a URL, so
 *     "/<TAB>/evil.example" would be followed as "//evil.example";
 *  2. it is exactly one of: a site path (one leading "/", the second character not "/", no backslash anywhere),
 *     "https://" with a host name and no userinfo, "mailto:" with one address, "tel:" with 3 to 20 digits or dashes.
 * The answer is the link REBUILT from its parsed parts (scheme and host in lower case, every character outside the
 * URL grammar percent-encoded), and that is what is stored, never the typed string. So no "javascript:", "data:",
 * protocol-relative or backslash trick passes. Fixed technical limits (not business values).
 */
final class SafeHref
{
    public const int MAX_LENGTH = 2048;

    /** Control, format, private, unassigned and surrogate characters, and every separator (space, line, paragraph). */
    private const string FORBIDDEN = '/[\p{C}\p{Z}]/u';

    /** The characters a URL may carry as they are (RFC 3986 unreserved and reserved, and "%" of an escape). */
    private const string URL_CHARACTER = '/[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/';

    private const string HOST_LABEL = '(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)';

    private const string MAIL_ADDRESS = '/\A[A-Za-z0-9._%+\-]+@[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\.[A-Za-z]{2,}\z/';

    /** The rebuilt link, or null when the rule refuses it. */
    public static function rebuild(string $href): ?string
    {
        if ($href === '' || strlen($href) > self::MAX_LENGTH || ! mb_check_encoding($href, 'UTF-8')) {
            return null;
        }
        if (preg_match(self::FORBIDDEN, $href) !== 0 || str_contains($href, '\\')) {
            return null;
        }

        $lower = strtolower($href);

        return match (true) {
            str_starts_with($href, '/') => self::sitePath($href),
            str_starts_with($lower, 'https://') => self::https(substr($href, strlen('https://'))),
            str_starts_with($lower, 'mailto:') => self::mailto(substr($href, strlen('mailto:'))),
            str_starts_with($lower, 'tel:') => self::tel(substr($href, strlen('tel:'))),
            default => null,
        };
    }

    private static function sitePath(string $href): ?string
    {
        if (str_starts_with($href, '//')) {
            return null;
        }
        [$path, $query, $fragment] = self::split($href);
        $rebuilt = self::encode($path).self::tail($query, $fragment);

        // The rebuilt link must still be a site path (an encoded form never starts with "//").
        return str_starts_with($rebuilt, '/') && ! str_starts_with($rebuilt, '//') ? $rebuilt : null;
    }

    private static function https(string $rest): ?string
    {
        $end = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $end);
        if ($authority === '' || str_contains($authority, '@')) {
            return null;
        }

        $port = null;
        $host = strtolower($authority);
        if (preg_match('/\A(.+):([0-9]{1,5})\z/', $host, $match) === 1) {
            [$host, $port] = [$match[1], (int) $match[2]];
            if ($port < 1 || $port > 65535) {
                return null;
            }
        }
        $label = self::HOST_LABEL;
        // A host name of at least two labels: a bare word names a machine inside some network, not a website.
        if (strlen($host) > 253 || preg_match("/\\A{$label}(?:\\.{$label})+\\z/", $host) !== 1) {
            return null;
        }

        [$path, $query, $fragment] = self::split(substr($rest, $end));
        if ($path !== '' && ! str_starts_with($path, '/')) {
            return null;
        }

        return 'https://'.$host.($port === null ? '' : ':'.$port).self::encode($path).self::tail($query, $fragment);
    }

    private static function mailto(string $address): ?string
    {
        return preg_match(self::MAIL_ADDRESS, $address) === 1 ? 'mailto:'.$address : null;
    }

    private static function tel(string $number): ?string
    {
        return preg_match('/\A\+?[0-9-]{3,20}\z/', $number) === 1 ? 'tel:'.$number : null;
    }

    /** @return array{string, string|null, string|null} path, query (without "?"), fragment (without "#") */
    private static function split(string $value): array
    {
        $fragment = null;
        $hash = strpos($value, '#');
        if ($hash !== false) {
            $fragment = substr($value, $hash + 1);
            $value = substr($value, 0, $hash);
        }
        $query = null;
        $mark = strpos($value, '?');
        if ($mark !== false) {
            $query = substr($value, $mark + 1);
            $value = substr($value, 0, $mark);
        }

        return [$value, $query, $fragment];
    }

    private static function tail(?string $query, ?string $fragment): string
    {
        return ($query === null ? '' : '?'.self::encode($query)).($fragment === null ? '' : '#'.self::encode($fragment));
    }

    /** Every byte outside the URL grammar percent-encoded; a "%" not followed by two hex digits is encoded too. */
    private static function encode(string $part): string
    {
        $out = '';
        $length = strlen($part);
        for ($i = 0; $i < $length; $i++) {
            $byte = $part[$i];
            if ($byte === '%') {
                $out .= preg_match('/\A[0-9A-Fa-f]{2}\z/', substr($part, $i + 1, 2)) === 1 ? '%' : '%25';

                continue;
            }
            $out .= preg_match(self::URL_CHARACTER, $byte) === 1 ? $byte : sprintf('%%%02X', ord($byte));
        }

        return $out;
    }
}
