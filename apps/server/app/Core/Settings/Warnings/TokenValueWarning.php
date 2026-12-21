<?php

declare(strict_types=1);

namespace App\Core\Settings\Warnings;

use App\Core\Ledger\Book;
use App\Core\Ledger\BookBalances;
use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;

/**
 * spec/08 check 13 (plan-WP-09 decision 8): a new tokens.per_taka changes what every token already held is worth.
 * The dialog shows the taka value of all outstanding tokens at the rate in force and at the new one (whole taka,
 * rounded down), from the ledger (BookBalances), whenever the rate changes.
 */
final class TokenValueWarning implements ConfirmWarning
{
    public const string KEY = 'tokens.per_taka';

    public function __construct(private readonly BookBalances $balances) {}

    public function keys(): array
    {
        return [self::KEY];
    }

    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array
    {
        $current = $settings->fresh(self::KEY);
        if (! is_int($value) || $value < 1 || ! is_int($current) || $current < 1 || $value === $current) {
            return [];
        }
        $tokens = $this->balances->outstanding(Book::RewardTokens);

        return [new WarningText('admin_settings.warning.token_value', [
            'tokens' => $tokens,
            'old' => intdiv($tokens, $current),
            'new' => intdiv($tokens, $value),
        ])];
    }
}
