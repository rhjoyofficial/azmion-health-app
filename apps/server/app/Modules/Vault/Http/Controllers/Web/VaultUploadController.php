<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Modules\Vault\Http\Controllers\NotBuiltYet;

/** An upload before it is confirmed: open, one page, the original PDF, give up (plan-WP-18 decisions 5 to 13; group A). */
final class VaultUploadController
{
    use NotBuiltYet;

    public function store(): never
    {
        self::notBuiltYet();
    }

    public function page(): never
    {
        self::notBuiltYet();
    }

    public function original(): never
    {
        self::notBuiltYet();
    }

    public function destroy(): never
    {
        self::notBuiltYet();
    }
}
