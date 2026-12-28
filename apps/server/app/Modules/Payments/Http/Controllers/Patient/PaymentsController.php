<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** My payments, and one of them. Not built yet: every address answers 404 until group B of WP-13a fills it. */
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
}
