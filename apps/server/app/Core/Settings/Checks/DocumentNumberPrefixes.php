<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.13 `documents.number_prefix`: each prefix 2 to 6 capital letters A to Z, for exactly the document kinds
 * receipt, invoice, credit_note and prescription (the definition requires the four keys; others are refused here). A value saved
 * before WP-17 has no prescription: then RX counts (PrescriptionNumber), and the next save asks for all four.
 *
 * plan-WP-13 decision 34: a number is unique over all papers and each kind counts for itself. So two kinds never have the same
 * letters, and no kind takes letters that another kind has ever had: its second paper would be refused.
 */
final class DocumentNumberPrefixes implements CrossSettingCheck
{
    private const string KEY = 'documents.number_prefix';

    private const array KINDS = ['receipt', 'invoice', 'credit_note', 'prescription'];

    public function keys(): array
    {
        return [self::KEY];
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
        if (count(array_unique($value)) !== count($value)) {
            return 'two kinds of paper must not have the same letters';
        }
        foreach ($this->everUsed() as $before) {
            foreach ($value as $kind => $prefix) {
                $other = array_search($prefix, $before, true);
                if ($other !== false && $other !== $kind) {
                    return "{$prefix} was used for {$other} before, so {$kind} cannot take it";
                }
            }
        }

        return null;
    }

    /** @return list<array<array-key, mixed>> the default and every value that was saved, a cancelled one too: it may have counted for an hour */
    private function everUsed(): array
    {
        $values = SettingChange::query()->where('key', self::KEY)->where('action', 'set')->get(['new_value'])->pluck('new_value')
            ->push(SettingDefinition::query()->where('key', self::KEY)->first()?->default_value);

        return array_values($values->filter(static fn (mixed $value): bool => is_array($value))->all());
    }
}
