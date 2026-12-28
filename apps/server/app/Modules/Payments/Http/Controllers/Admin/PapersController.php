<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** All papers, and one as a file. Not built yet: every address answers 404 until group D of WP-13a fills it. */
final class PapersController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
