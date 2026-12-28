<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A patient asked for money back: written down by support, answered by finance. Not built yet: every address answers 404 until group C of WP-13a fills it. */
final class RefundRequestsController
{
    public function store(): never
    {
        throw new NotFoundHttpException;
    }

    public function answer(): never
    {
        throw new NotFoundHttpException;
    }
}
