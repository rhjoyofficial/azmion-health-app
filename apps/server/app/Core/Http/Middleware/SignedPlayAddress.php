<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Files\FileStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For a route that answers with FileStore::play(): refuses an address nobody signed (403) before the limiter behind it
 * counts. The visitors of a mobile operator share one address on the internet; without this, one phone that asks for
 * nonsense would use up the count of all of them. The check costs one hash and asks no database.
 *
 *   ->middleware([SiteRobotsHeader::class, SignedPlayAddress::class, 'throttle:site_video'])
 */
final class SignedPlayAddress
{
    public function __construct(private readonly FileStore $files) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->files->assertPlayLink($request);

        return $next($request);
    }
}
