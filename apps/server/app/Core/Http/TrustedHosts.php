<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * The names this server answers for (plan-WP-07 B-N2H, verifier round 2 N2): the name in the configured public
 * address (APP_URL) and the names listed in TRUSTED_HOSTS (`config('app.trusted_hosts')`), each as an exact name. No
 * subdomain is trusted unless it is listed. bootstrap/app.php hands patterns() to the framework's TrustHosts
 * middleware, which refuses any other name wherever the address of the call is read (404), so no redirect, page
 * address or link is built from a name the caller chose. The framework leaves the check off on a developer PC
 * (`local`) and in the tests.
 *
 * Fail closed: when no name can be read (a wrong APP_URL and an empty list) nobody is trusted. An empty list would
 * mean "trust every name" to the framework, so NOBODY, a pattern no name matches, is returned instead.
 */
final class TrustedHosts
{
    /** A pattern that matches no name at all. */
    public const string NOBODY = '(?!)';

    /** A plain name: letters, digits, dots and hyphens; no port, path, space or pattern sign. */
    private const string NAME = '/\A[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?\z/';

    /** @return non-empty-list<string> one exact-match pattern per trusted name */
    public static function patterns(): array
    {
        $configured = config('app.url');
        $listed = config('app.trusted_hosts');
        $names = [is_string($configured) ? parse_url($configured, PHP_URL_HOST) : null, ...(is_array($listed) ? $listed : [])];

        $patterns = [];
        foreach ($names as $name) {
            $name = is_string($name) ? strtolower(trim($name)) : '';
            if (preg_match(self::NAME, $name) === 1) {
                $patterns['^'.preg_quote($name).'$'] = true;
            }
        }

        return $patterns === [] ? [self::NOBODY] : array_keys($patterns);
    }
}
