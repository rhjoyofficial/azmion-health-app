<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** How to pay a booking: the lines, the wallet, the sum. Not built yet: every address answers 404 until group B of WP-13a fills it. */
final class PayPageController
{
    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
