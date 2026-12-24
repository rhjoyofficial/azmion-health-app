<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A film that is stuck or failed: try again, give up (plan-WP-23 decision 7). Every action is a 404 until it is built. */
final class FilmRunController
{
    public function tryAgain(): never
    {
        throw new NotFoundHttpException;
    }

    public function giveUp(): never
    {
        throw new NotFoundHttpException;
    }
}
