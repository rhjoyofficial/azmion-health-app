<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Settings\SettingsService;
use Closure;

/** A refused page or original PDF as the answer of the two routes: the reason is the problem code (plan-WP-18 decisions 7, 9 and 13). */
final class UploadProblem
{
    /**
     * @template T
     *
     * @param  Closure(): T  $upload
     * @return T
     *
     * @throws VaultProblem
     */
    public static function answer(Closure $upload): mixed
    {
        try {
            return $upload();
        } catch (UploadRefused $refused) {
            $values = $refused->why === 'size' ? ['mb' => app(SettingsService::class)->int('vault.pdf_original_max_mb')] : [];

            throw new VaultProblem($refused->reason, $refused->status, 'file', $values, $refused->why, $refused->retryAfter);
        }
    }
}
