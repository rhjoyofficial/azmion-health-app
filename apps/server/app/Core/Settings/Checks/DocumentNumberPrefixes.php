<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.13 `documents.number_prefix`: each prefix 2 to 6 capital letters A to Z, for exactly the document kinds
 * receipt, invoice and credit_note (the definition requires the three keys; others are refused here).
 */
final class DocumentNumberPrefixes implements CrossSettingCheck
{
    private const array KINDS = ['receipt', 'invoice', 'credit_note'];

    public function keys(): array
    {
        return ['documents.number_prefix'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }

        foreach ($value as $kind => $prefix) {
            if (! in_array($kind, self::KINDS, true)) {
                return "holds the unknown document kind {$kind}; kinds: ".implode(', ', self::KINDS);
            }
            if (! is_string($prefix) || preg_match('/\A[A-Z]{2,6}\z/', $prefix) !== 1) {
                return "{$kind} must be 2 to 6 capital letters";
            }
        }

        return null;
    }
}
