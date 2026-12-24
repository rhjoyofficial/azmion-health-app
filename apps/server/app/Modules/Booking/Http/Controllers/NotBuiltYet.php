<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The answer of a route whose name, permission and limiter are fixed before its work is built (plan-WP-12, step 1): a 404. The
 * group that builds the route replaces it; no controller may still use this when WP-12a is stitched.
 */
trait NotBuiltYet
{
    private static function notBuiltYet(): never
    {
        throw new NotFoundHttpException;
    }
}
