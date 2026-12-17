<?php

declare(strict_types=1);

namespace App\Core\Http;

use RuntimeException;

/**
 * The ONE builder of a link that leaves the server in a message: an SMS, a push, a mail, a stored notice
 * (plan-WP-07 B-N2, verifier round 2 N2). The address comes from the configured public address, `config('app.url')`
 * (APP_URL), and never from the current call: the address a caller names is the caller's choice, so a link built
 * from it could carry any domain to the person who gets the message (the freeze link of a phone move did).
 * tests/Architecture/OutboundLinksTest.php keeps every other way of building an address out of app/.
 *
 * Fail closed: when APP_URL cannot be used (empty, not http or https, a login, query or fragment in it, or plain http
 * outside a developer PC and the tests) this throws, and the action that needed the link changes nothing. A message
 * with a wrong link is worse than no message.
 */
final class PublicUrl
{
    /**
     * The public address of a path of this server, for example to('/freeze/<token>').
     *
     * @throws RuntimeException when the configured address cannot be used
     */
    public static function to(string $path): string
    {
        return self::base().'/'.ltrim($path, '/');
    }

    /**
     * The configured public address without a closing slash.
     *
     * @throws RuntimeException when the configured address cannot be used
     */
    public static function base(): string
    {
        $configured = config('app.url');
        $base = is_string($configured) ? rtrim($configured, '/') : '';
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
        $usable = $base !== ''
            && preg_match('/[\s\x00-\x1F]/', $base) !== 1
            && in_array($scheme, ['http', 'https'], true)
            && is_string(parse_url($base, PHP_URL_HOST)) && parse_url($base, PHP_URL_HOST) !== ''
            && parse_url($base, PHP_URL_USER) === null && parse_url($base, PHP_URL_PASS) === null
            && parse_url($base, PHP_URL_QUERY) === null && parse_url($base, PHP_URL_FRAGMENT) === null;

        if (! $usable) {
            throw new RuntimeException('APP_URL is not a usable public address (https://host): no link can be put into a message.');
        }
        if ($scheme !== 'https' && ! app()->environment('local', 'testing')) {
            throw new RuntimeException('APP_URL must be an https address outside a developer PC: no link can be put into a message.');
        }

        return $base;
    }
}
