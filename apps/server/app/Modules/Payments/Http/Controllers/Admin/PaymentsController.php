<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** All payments; one that the bank calls risky is let through or sent back here. Not built yet: every address answers 404 until group C of WP-13a fills it. */
final class PaymentsController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function show(): never
    {
        throw new NotFoundHttpException;
    }

    public function release(): never
    {
        throw new NotFoundHttpException;
    }

    public function refuse(): never
    {
        throw new NotFoundHttpException;
    }
}
