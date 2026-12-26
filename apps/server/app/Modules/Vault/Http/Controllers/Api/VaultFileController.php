<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\DoctorFiles;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultPages;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A page, or the kept original PDF, in the two apps (plan-WP-18 decision 14). The token says which app asks, and so which
 * rule: a doctor who is also a patient reads their own vault in the patient app only.
 */
final class VaultFileController
{
    public function __invoke(Request $request, string $file, ItemPages $pages, DoctorFiles $doctorFiles, VaultAccess $access): StreamedResponse
    {
        $user = VaultPages::user($request);
        if ($user->tokenCan('app:doctor')) {
            return $doctorFiles->serve($request, $user, $file);
        }

        return $pages->serve($request, $file, fn (VaultItem $item, bool $isOriginal) => $access->authorizeItem($user, $item, $isOriginal ? VaultRight::Original : VaultRight::Read));
    }
}
