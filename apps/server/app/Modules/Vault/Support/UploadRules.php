<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Settings\SettingsService;

/** What the browser has to know before it sends a page: the type UploadRules of types/vault-pages.d.ts, for the patient and for a lab. */
final class UploadRules
{
    /** What the vault can read (plan-WP-18 decisions 6 and 8); the setting `uploads.allowed_types` may allow less. */
    private const array READABLE = ['application/pdf', 'image/jpeg', 'image/png'];

    /** @return array{accept: list<string>, originalMb: int, targetBytes: int, minEdgePx: int, maxPages: int, pdfOriginalMb: int} */
    public static function of(SettingsService $settings): array
    {
        return [
            'accept' => array_values(array_intersect(self::READABLE, $settings->list('uploads.allowed_types'))),
            'originalMb' => $settings->int('uploads.max_original_mb'),
            'targetBytes' => $settings->int('uploads.target_kb') * 1024,
            'minEdgePx' => UploadLimits::MIN_EDGE_PX,
            'maxPages' => $settings->int('vault.item_max_pages'),
            'pdfOriginalMb' => $settings->int('vault.pdf_original_max_mb'),
        ];
    }
}
