<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The second person says yes or no to what somebody asked (TwoPeople). Not built yet: every address answers 404 until group C of WP-13a fills it. */
final class ApprovalsController
{
    public function approve(): never
    {
        throw new NotFoundHttpException;
    }

    public function refuse(): never
    {
        throw new NotFoundHttpException;
    }
}
