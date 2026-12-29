<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Payments\Http\Support\PaperFile;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

/** The papers of the app, as a file. The token says who asks, so the address is not signed. */
final class PapersController
{
    public function show(#[CurrentUser] User $user, PaperFile $file, string $invoice): Response
    {
        return $file->toPayer($user, $invoice);
    }
}
