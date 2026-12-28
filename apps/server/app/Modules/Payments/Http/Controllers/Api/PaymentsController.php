<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The payment pages of the app: the lines before paying, one payment while the bank is asked, my payments. Not built yet: every address answers 404 until group B of WP-13a fills it. */
final class PaymentsController
{
    public function quote(): never
    {
        throw new NotFoundHttpException;
    }

    public function state(): never
    {
        throw new NotFoundHttpException;
    }

    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
