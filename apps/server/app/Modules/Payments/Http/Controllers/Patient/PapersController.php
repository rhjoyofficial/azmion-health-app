<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Models\User;
use App\Modules\Payments\Http\Support\PaperFile;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

/** A receipt, an invoice or a credit note of my own, as a file. The address is signed, and the right is asked again. */
final class PapersController
{
    public function show(#[CurrentUser] User $user, PaperFile $file, string $invoice): Response
    {
        return $file->toPayer($user, $invoice);
    }
}
