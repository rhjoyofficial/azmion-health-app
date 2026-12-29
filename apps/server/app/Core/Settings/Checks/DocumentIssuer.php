<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-13 decision 35, `documents.issuer`: plain texts; a paper never leaves without a name and an address on it.
 * The one home of who we are: the contact page and the papers read it. The e-mail address may be left out (15b).
 */
final class DocumentIssuer implements CrossSettingCheck
{
    private const array LONGEST = ['name' => 120, 'address' => 200, 'phone' => 30, 'bin' => 30, 'email' => 120];

    public function keys(): array
    {
        return ['documents.issuer'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        foreach ($value as $field => $text) {
            if (! is_string($field) || ! isset(self::LONGEST[$field])) {
                return "holds the unknown field {$field}; fields: ".implode(', ', array_keys(self::LONGEST));
            }
            if (! is_string($text) || mb_strlen($text) > self::LONGEST[$field] || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $text) !== 0) {
                return "{$field} must be one line of at most ".self::LONGEST[$field].' characters';
            }
        }

        $email = $value['email'] ?? '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'email must be an e-mail address';
        }

        return trim((string) ($value['name'] ?? '')) === '' || trim((string) ($value['address'] ?? '')) === '' ? 'name and address must not be empty' : null;
    }
}
