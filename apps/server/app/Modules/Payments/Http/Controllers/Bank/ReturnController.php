<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Bank;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The browser of a payer comes back from the page of the bank, without a session. Not built yet: every address answers 404 until group A of WP-13a fills it. */
final class ReturnController
{
    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
