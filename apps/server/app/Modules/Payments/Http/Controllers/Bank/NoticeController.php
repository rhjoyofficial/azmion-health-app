<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Bank;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The bank tells us that something happened. It is not believed: it only makes us ask. Not built yet: every address answers 404 until group A of WP-13a fills it. */
final class NoticeController
{
    public function store(): never
    {
        throw new NotFoundHttpException;
    }
}
