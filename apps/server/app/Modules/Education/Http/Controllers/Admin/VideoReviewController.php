<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The approval of doctors' videos (plan-WP-23 decisions 14 and 15). Every action is a 404 until it is built. */
final class VideoReviewController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function store(): never
    {
        throw new NotFoundHttpException;
    }
}
