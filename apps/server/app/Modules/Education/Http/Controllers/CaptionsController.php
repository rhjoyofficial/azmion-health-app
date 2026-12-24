<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The subtitles of a video, for doctors and staff (plan-WP-23 decision 24). Every action is a 404 until it is built. */
final class CaptionsController
{
    public function store(): never
    {
        throw new NotFoundHttpException;
    }

    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
