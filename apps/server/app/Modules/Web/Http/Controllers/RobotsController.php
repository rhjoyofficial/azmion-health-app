<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Illuminate\Http\Response;

/**
 * GET /robots.txt (site.robots). Stub of round 1: the answer of a website that is closed to search engines (plan-WP-10
 * decision 12), whatever the setting says; the rules of an open website come with the real controller.
 */
final class RobotsController
{
    public function __invoke(): Response
    {
        return new Response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
