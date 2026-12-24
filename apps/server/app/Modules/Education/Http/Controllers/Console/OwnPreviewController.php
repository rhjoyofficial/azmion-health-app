<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Console;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The pieces and the cover of an own video that nobody else may see yet. Every action is a 404 until it is built. */
final class OwnPreviewController
{
    public function piece(): never
    {
        throw new NotFoundHttpException;
    }

    public function cover(): never
    {
        throw new NotFoundHttpException;
    }
}
