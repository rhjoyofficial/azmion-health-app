<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Http\PublicUrl;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

/**
 * Every address the public website gives out (plan-WP-10 decision 9): a named route, the language, and for a full
 * address the configured public one (PublicUrl). Nothing here reads the request's host or the Referer, and it is the one
 * file of the website that may call route() (OutboundLinksTest).
 *
 *   SiteUrl::path('site.blog.post', $locale, ['slug' => $slug])   /bn/blog/first-post       for a link on a page
 *   SiteUrl::full('site.blog', $locale)                           https://.../bn/blog       for the head, a feed, a redirect
 *
 * The address of a page always starts with its language, /bn or /en: anything else throws, because such a link would
 * leave the website or lose the language. Parameters the route has no place for become its query.
 */
final class SiteUrl
{
    /** A page of the website: a language, then plain words (slugs and ids), then perhaps a query. */
    private const string PAGE = '~\A/(?:bn|en)(?:/[A-Za-z0-9-]+)*(?:\?[^\s\\\\#]*)?\z~';

    /**
     * The path of a page, for a link inside the website.
     *
     * @param  array<string, mixed>  $parameters
     *
     * @throws InvalidArgumentException when a part of the path is no plain word, or the result is not the address of a page
     */
    public static function path(string $route, string $locale, array $parameters = []): string
    {
        $parameters = [...$parameters, 'locale' => $locale];
        // The generator puts a value into the path as it is, so a "?" or a "/" in it would make another address.
        foreach (Route::getRoutes()->getByName($route)?->parameterNames() ?? [] as $name) {
            $value = $parameters[$name] ?? null;
            if (! is_string($value) || preg_match('/\A[A-Za-z0-9-]+\z/', $value) !== 1) {
                throw new InvalidArgumentException("SiteUrl: {$name} of {$route} is a plain word: letters, digits and hyphens.");
            }
        }

        return self::page(route($route, $parameters, absolute: false));
    }

    /**
     * The full address of a page, from APP_URL.
     *
     * @param  array<string, mixed>  $parameters
     *
     * @throws InvalidArgumentException when the result is not the address of a website page
     */
    public static function full(string $route, string $locale, array $parameters = []): string
    {
        return self::absolute(self::path($route, $locale, $parameters));
    }

    /**
     * The full address of a path that path() made.
     *
     * @throws InvalidArgumentException when it is not the path of a website page
     */
    public static function absolute(string $path): string
    {
        return PublicUrl::to(self::page($path));
    }

    /** The full address of a file of the website, for example the picture of a link preview. */
    public static function file(string $path): string
    {
        return PublicUrl::to($path);
    }

    /**
     * The path of a page of another surface or another work package, or null while its route does not exist: a public
     * page never holds a dead link (plan-WP-10 decisions 19 and 29).
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function other(string $route, array $parameters = []): ?string
    {
        return self::has($route) ? route($route, $parameters, absolute: false) : null;
    }

    /** Is there a route of this name? */
    public static function has(string $route): bool
    {
        return Route::has($route);
    }

    private static function page(string $path): string
    {
        if (preg_match(self::PAGE, $path) !== 1) {
            throw new InvalidArgumentException('SiteUrl: the address of a website page starts with its language, /bn or /en, and holds plain words only.');
        }

        return $path;
    }
}
