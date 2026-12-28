<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The first page of finance: what waits for somebody. Not built yet: every address answers 404 until group C of WP-13a fills it. */
final class MoneyHomeController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }
}
