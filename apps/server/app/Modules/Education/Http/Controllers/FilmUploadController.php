<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The film in pieces, for doctors and staff (plan-WP-23 decisions 1 to 4). Every action is a 404 until it is built. */
final class FilmUploadController
{
    public function open(): never
    {
        throw new NotFoundHttpException;
    }

    public function state(): never
    {
        throw new NotFoundHttpException;
    }

    public function piece(): never
    {
        throw new NotFoundHttpException;
    }

    public function complete(): never
    {
        throw new NotFoundHttpException;
    }
}
