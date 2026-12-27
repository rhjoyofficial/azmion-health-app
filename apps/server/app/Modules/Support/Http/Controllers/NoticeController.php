<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

/** WP-15a group B: the notice centre, one page for patients, doctors and staff (plan-WP-15 decision 16). Not built yet: 404. */
final class NoticeController
{
    public function index(): never
    {
        abort(404);
    }

    public function read(): never
    {
        abort(404);
    }
}
