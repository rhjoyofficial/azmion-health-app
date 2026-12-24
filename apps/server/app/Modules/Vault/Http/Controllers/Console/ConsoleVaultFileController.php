<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Console;

use App\Modules\Vault\Support\DoctorFiles;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A page of an item a doctor may read (plan-WP-18 decisions 14 and 42). */
final class ConsoleVaultFileController
{
    public function __invoke(Request $request, string $file, DoctorFiles $files): StreamedResponse
    {
        return $files->serve($request, VaultPages::user($request), $file);
    }
}
