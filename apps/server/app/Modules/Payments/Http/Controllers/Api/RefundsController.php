<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The app asks for money back, or for it in the wallet. Not built yet: every address answers 404 until group B of WP-13a fills it. */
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
