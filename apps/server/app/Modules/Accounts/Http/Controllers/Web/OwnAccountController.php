<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use Illuminate\Http\RedirectResponse;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PA-92, the move of a dependant to their own login (plan-WP-08 decision 38). Part F3 fills it; until then the page does
 * not exist (404).
 */
final class OwnAccountController
{
    public function show(): Response
    {
        throw new NotFoundHttpException;
    }

    public function start(): RedirectResponse
    {
        throw new NotFoundHttpException;
    }
}
