<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use SensitiveParameter;

/**
 * Was a notice signed with the password of our store (plan-WP-13 decision 11)? The rule is the one of the bank's own library
 * (SslCommerzNotification::SSLCOMMERZ_hash_verify): the fields named in `verify_key` and the md5 of the password, in the order of their
 * names, "name=value" joined by "&", then md5. It keeps noise away and proves no payment: only the answer of the bank to our own
 * question does.
 */
final class SslCommerzSign
{
    private const int FIELDS_MAX = 60;

    /** What we read must stand under the signature, or somebody could put it next to a right one. */
    private const array READ_BY_US = ['tran_id', 'status', 'val_id'];

    /** @param array<array-key, mixed> $body as it was sent, nothing trimmed */
    public static function isRight(array $body, #[SensitiveParameter] string $password): bool
    {
        $sign = $body['verify_sign'] ?? null;
        $names = $body['verify_key'] ?? null;
        if ($password === '' || ! is_string($sign) || ! is_string($names) || ! isset($body['tran_id'], $body['status'])) {
            return false;
        }
        $keys = explode(',', $names, self::FIELDS_MAX + 2);
        if (count($keys) > self::FIELDS_MAX || array_diff(array_intersect(self::READ_BY_US, array_keys($body)), $keys) !== []) {
            return false;
        }
        $signed = [];
        foreach ($keys as $key) {
            $value = $body[$key] ?? null;
            if (! is_string($value)) {
                return false;
            }
            $signed[$key] = $value;
        }
        $signed['store_passwd'] = md5($password);
        ksort($signed);
        $text = implode('&', array_map(static fn (int|string $key, string $value): string => "{$key}={$value}", array_keys($signed), $signed));

        return hash_equals(md5($text), $sign);
    }
}
