<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/**
 * The addresses of a person's vault on the patient website, as paths: they never hold a host, so none can come from the request
 * (OutboundLinksTest). The routes are in routes/web-items.php and routes/web-shares.php.
 */
final class VaultAddress
{
    /** The vault itself, or the page under it. */
    public static function of(string $personId, string $page = ''): string
    {
        return "/app/people/{$personId}/vault".($page === '' ? '' : "/{$page}");
    }

    public static function item(string $personId, string $itemId): string
    {
        return self::of($personId, "items/{$itemId}");
    }

    /** One kind of measured value through time; null for a kind that is not in our list, which has no page. */
    public static function kind(string $personId, ?string $typeId): ?string
    {
        return $typeId === null ? null : self::of($personId, "values/{$typeId}");
    }

    /** A prescription signed here is read on its own page (plan-WP-17 decision 36); that address names no person. */
    public static function prescription(string $prescriptionId): string
    {
        return "/app/prescriptions/{$prescriptionId}";
    }

    public static function upload(string $personId, string $uploadId): string
    {
        return self::of($personId, "uploads/{$uploadId}");
    }
}
