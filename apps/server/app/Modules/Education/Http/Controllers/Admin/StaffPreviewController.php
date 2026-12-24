<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The two versions and the cover of a video on the pages of the staff. Every action is a 404 until it is built. */
final class StaffPreviewController
{
    public function play(): never
    {
        throw new NotFoundHttpException;
    }

    public function piece(): never
    {
        throw new NotFoundHttpException;
    }

    public function cover(): never
    {
        throw new NotFoundHttpException;
    }
}
