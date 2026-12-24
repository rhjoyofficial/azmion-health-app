<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The topics of the health videos. None is deleted: it is switched off. Every action is a 404 until it is built. */
final class VideoTopicsController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function store(): never
    {
        throw new NotFoundHttpException;
    }

    public function update(): never
    {
        throw new NotFoundHttpException;
    }
}
