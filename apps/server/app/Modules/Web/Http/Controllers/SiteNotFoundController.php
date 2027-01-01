<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

/**
 * GET /{sitePath} (site.fallback): every path no route knows, outside the signed-in areas, the API and the asset folders,
 * is the website's own 404 (plan-WP-10 decision 15). Without this route the framework would answer with the page of the
 * signed-in surfaces: other shared props, no limiter, no robots header.
 */
final class SiteNotFoundController
{
    /**
     * First path parts that are not the website's: a path under one keeps the answer it has without this route (the
     * 404 of its own surface).
     */
    public const array OTHER_AREAS = [
        'app', 'console', 'admin', 'hw', 'api', 'dev', 'horizon', 'storage', 'sanctum', 'broadcasting', '_inertia', 'build', 'brand', 'media', 'up',
    ];

    /**
     * First path parts that only take a POST: opened in a browser they answer 405, and a GET route over them would
     * turn that into a 404. SiteRoutesTest finds a new one that is missing here.
     */
    public const array POST_ONLY = ['locale', 'sign-out', 'session', 'step-up', 'webhooks', 'policy-reports'];

    public function __invoke(): never
    {
        abort(404);
    }

    /** The pattern of {sitePath}. */
    public static function pattern(): string
    {
        $others = implode('|', array_map(preg_quote(...), [...self::OTHER_AREAS, ...self::POST_ONLY]));

        return "(?!(?:{$others})(?:/|$)).+";
    }
}
