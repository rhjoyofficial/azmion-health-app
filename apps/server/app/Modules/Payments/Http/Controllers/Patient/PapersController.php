<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A receipt, an invoice or a credit note of my own, as a file. Not built yet: every address answers 404 until group D of WP-13a fills it. */
final class PapersController
{
    public function show(): never
    {
        throw new NotFoundHttpException;
    }
}
