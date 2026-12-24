<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ItemPages;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultPages;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A page, or the kept original PDF, on the patient website (plan-WP-18 decision 14): a signed link, then the item's rule. */
final class VaultFileController
{
    public function __invoke(Request $request, string $file, ItemPages $pages, VaultAccess $access): StreamedResponse
    {
        $viewer = VaultPages::user($request);

        return $pages->serve($request, $file, fn (VaultItem $item, bool $isOriginal) => $access->authorizeItem($viewer, $item, $isOriginal ? VaultRight::Original : VaultRight::Read));
    }
}
