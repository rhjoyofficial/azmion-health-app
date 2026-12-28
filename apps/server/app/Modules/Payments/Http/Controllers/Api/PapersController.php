<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The papers of the app, as a file. Not built yet: every address answers 404 until group D of WP-13a fills it. */
final class PapersController
{
    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
