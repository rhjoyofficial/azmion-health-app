<?php

declare(strict_types=1);

use App\Modules\Payments\Gateway\SslCommerzSign;
use Tests\Support\SslCommerzFake as Bank;

/*
 * Is a notice signed with the password of our store (plan-WP-13 decision 11)? A filter against noise, never a proof of a payment. The
 * rule is the one of the bank's own library, SslCommerzNotification::SSLCOMMERZ_hash_verify; its page does not print one.
 */

const SSLC_SIGNED = 'PTESTNUMBER000000000000000001';

it('takes what the bank signed, whatever signs stand in a value', function (array $but): void {
    expect(SslCommerzSign::isRight(Bank::notice(SSLC_SIGNED, $but), Bank::PASSWORD))->toBeTrue();
})->with([[[]], [['card_issuer' => ' Bank & Sons = 1 ']], [['value_d' => 'a&']], [['card_issuer' => 'সোনালী ব্যাংক']], [['status' => 'FAILED', 'val_id' => '']]]);

it('takes nothing else', function (Closure $spoil): void {
    expect(SslCommerzSign::isRight($spoil(Bank::notice(SSLC_SIGNED)), Bank::PASSWORD))->toBeFalse();
})->with([
    'another password' => [fn () => fn (): array => Bank::notice(SSLC_SIGNED, [], 'another')],
    'another state' => [fn () => fn (array $body): array => [...$body, 'status' => 'FAILED']],
    'another number' => [fn () => fn (array $body): array => [...$body, 'tran_id' => 'PANOTHER']],
    'no signature' => [fn () => fn (array $body): array => array_diff_key($body, ['verify_sign' => 1])],
    'no list of fields' => [fn () => fn (array $body): array => array_diff_key($body, ['verify_key' => 1])],
    'an empty signature' => [fn () => fn (array $body): array => [...$body, 'verify_sign' => '']],
    'a signature that PHP takes for a number' => [fn () => fn (array $body): array => [...$body, 'verify_sign' => '0']],
    'a field is missing' => [fn () => fn (array $body): array => array_diff_key($body, ['amount' => 1])],
    'nothing at all' => [fn () => fn (): array => []],
]);

it('takes no signature that leaves out what we read: our number, the state, the id of the validation', function (string $field): void {
    $body = Bank::notice(SSLC_SIGNED);
    $signed = array_diff_key($body, array_flip(['verify_sign', 'verify_key', 'cus_fax', 'cus_name', $field]));
    ksort($signed);
    $all = [...$signed, 'store_passwd' => md5(Bank::PASSWORD)];
    ksort($all);
    $body['verify_key'] = implode(',', array_keys($signed));
    $body['verify_sign'] = md5(implode('&', array_map(static fn (string $key, string $value): string => "{$key}={$value}", array_keys($all), $all)));

    expect(SslCommerzSign::isRight($body, Bank::PASSWORD))->toBeFalse()
        // Only this field makes the difference.
        ->and(SslCommerzSign::isRight(array_diff_key($body, [$field => 1]), Bank::PASSWORD))->toBe($field === 'val_id');
})->with(['tran_id', 'status', 'val_id']);

it('is never right while we have no password', function (): void {
    expect(SslCommerzSign::isRight(Bank::notice(SSLC_SIGNED, [], ''), ''))->toBeFalse();
});
