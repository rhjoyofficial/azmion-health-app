<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Console;

use App\Modules\Vault\Http\Controllers\NotBuiltYet;

/** Shared with me, for a doctor (plan-WP-18 decision 42; group D). */
final class SharedRecordsController
{
    use NotBuiltYet;

    public function index(): never
    {
        self::notBuiltYet();
    }

    public function person(): never
    {
        self::notBuiltYet();
    }

    public function item(): never
    {
        self::notBuiltYet();
    }
}
