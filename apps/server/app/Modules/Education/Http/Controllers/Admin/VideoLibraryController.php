<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The library of the staff and the company videos (plan-WP-23 "Routes"). Every action is a 404 until it is built. */
final class VideoLibraryController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function show(): never
    {
        throw new NotFoundHttpException;
    }

    public function history(): never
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

    public function destroy(): never
    {
        throw new NotFoundHttpException;
    }

    public function anotherFilm(): never
    {
        throw new NotFoundHttpException;
    }

    public function cover(): never
    {
        throw new NotFoundHttpException;
    }

    public function unpublish(): never
    {
        throw new NotFoundHttpException;
    }

    public function publishAgain(): never
    {
        throw new NotFoundHttpException;
    }
}
