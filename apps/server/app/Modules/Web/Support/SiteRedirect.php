<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * The one redirect of a public list whose address holds something the list refuses: a bad filter, a stale or crooked
 * cursor (plan-WP-10 decision 8). It leads to the same list with only the parameters that passed, for a full load and an
 * in-page visit alike. Nothing is flashed (there is no session), and neither the Referer nor the request's host is read.
 *
 * The caller gives the values that PASSED its checks, without the refused one (else the redirect comes back to itself).
 * Here a parameter the list does not know is dropped once more, and so is every value that is no text or number. A good
 * search text stays: it is the visitor's own address, one step later (lead decision T2).
 */
final class SiteRedirect
{
    /** The parameters of each public list; `filter` holds its keys. site.videos is group V's list. */
    private const array PARAMETERS = [
        'site.doctors' => ['q' => true, 'filter' => ['speciality', 'language', 'sex', 'fee_min', 'fee_max', 'available_from'], 'cursor' => true],
        'site.blog' => ['topic' => true, 'cursor' => true],
        'site.videos' => ['q' => true, 'topic' => true, 'cursor' => true],
    ];

    /**
     * @param  array<array-key, mixed>  $passed  parameter => value, `filter` as a map, as in the query
     *
     * @throws InvalidArgumentException when the route is no public list
     */
    public static function toList(string $route, string $locale, array $passed): RedirectResponse
    {
        $known = self::PARAMETERS[$route] ?? throw new InvalidArgumentException("SiteRedirect: {$route} is no public list.");

        $query = [];
        foreach ($known as $name => $keys) {
            $value = $passed[$name] ?? null;
            if (is_array($keys)) {
                $value = is_array($value) ? array_filter(array_intersect_key($value, array_flip($keys)), self::isPlain(...)) : [];
            }
            if (is_array($keys) ? $value !== [] : self::isPlain($value)) {
                $query[$name] = $value;
            }
        }

        return new RedirectResponse(SiteUrl::full($route, $locale, $query));
    }

    private static function isPlain(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && $value !== '');
    }
}
