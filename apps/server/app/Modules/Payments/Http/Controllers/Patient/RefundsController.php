<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Asking for money back, and "into my wallet instead". Not built yet: every address answers 404 until group B of WP-13a fills it. */
final class RefundsController
{
    public function ask(): never
    {
        throw new NotFoundHttpException;
    }

    public function toWallet(): never
    {
        throw new NotFoundHttpException;
    }
}
