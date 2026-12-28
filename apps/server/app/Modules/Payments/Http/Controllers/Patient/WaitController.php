<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** "We are asking the bank", and the question whether the answer is there. Not built yet: every address answers 404 until group B of WP-13a fills it. */
final class WaitController
{
    public function show(): never
    {
        throw new NotFoundHttpException;
    }

    public function state(): never
    {
        throw new NotFoundHttpException;
    }
}
