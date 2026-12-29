<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Contracts\GatewayFailed;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Reads what SSLCommerz says about our numbers (plan-WP-13 decisions 11 to 13). Strict: a paid try that cannot be read, or an answer that
 * is not whole, is GatewayFailed, "nothing is known, ask again". It never becomes "not paid" and never a sum of 0.
 */
final class SslCommerzAnswer
{
    private const array PAID = ['VALID', 'VALIDATED'];

    /** PENDING is not explained by the bank's page: as far as we know the page stands open. */
    private const array NOT_PAID = ['FAILED' => BankState::Failed, 'CANCELLED' => BankState::Cancelled, 'EXPIRED' => BankState::Expired,
        'UNATTEMPTED' => BankState::Unattempted, 'PENDING' => BankState::Unattempted];

    /** The words the page names. Anything else may be somebody's text. */
    private const array BRANDS = ['VISA', 'MASTER', 'AMEX', 'IB', 'MOBILE BANKING'];

    /** We take the time for the one of the bank's own country; its page does not say so. It only sorts the tries. */
    private const string ZONE = 'Asia/Dhaka';

    /**
     * The list under one number of ours.
     *
     * @param  array<array-key, mixed>  $answer
     * @return list<BankTry> sorted, the last word of the bank last
     */
    public static function tries(array $answer, string $tranId): array
    {
        self::letIn($answer);
        $elements = $answer['element'] ?? null;
        $elements = is_array($elements) ? array_values($elements) : [];
        $paid = [];
        $others = [];
        $unclear = null;
        foreach ($elements as $element) {
            if (! is_array($element)) {
                $unclear = 'a list that is not whole';

                continue;
            }
            if (($element['tran_id'] ?? null) !== $tranId) {
                throw new GatewayFailed('a try of another number');
            }
            $status = $element['status'] ?? null;
            if (in_array($status, self::PAID, true)) {
                $paid[] = self::paid($element);
            } elseif (is_string($status) && isset(self::NOT_PAID[$status])) {
                $others[] = new BankTry(self::NOT_PAID[$status], self::number($element, 'bank_tran_id'), at: self::time($element));
            } else {
                $unclear = 'a try with a new word';
            }
        }
        if (self::count($answer['no_of_trans_found'] ?? null) !== count($elements)) {
            $unclear ??= 'a list that is not whole';
        }
        if ($paid === [] && $unclear !== null) {
            throw new GatewayFailed($unclear);
        }
        if ($paid === [] && count($others) > 1 && array_any($others, static fn (BankTry $try): bool => $try->at === null)) {
            throw new GatewayFailed('tries without a time');
        }

        return self::sorted([...$paid, ...$others]);
    }

    /**
     * The answer about one validation. Null: there is none, or it belongs to another number; the list decides.
     *
     * @param  array<array-key, mixed>  $answer
     */
    public static function validation(array $answer, string $tranId): ?BankTry
    {
        self::letIn($answer);
        $status = $answer['status'] ?? null;
        if ($status === 'INVALID_TRANSACTION') {
            return null;
        }
        if (! in_array($status, self::PAID, true)) {
            throw new GatewayFailed('a try with a new word');
        }

        return ($answer['tran_id'] ?? null) === $tranId ? self::paid($answer) : null;
    }

    /**
     * One money is one try, also when both answers name it. Then the answer about the validation counts, the full one; a risk that only
     * one of them names is a risk.
     *
     * @param  list<BankTry>  $tries
     * @return list<BankTry>
     */
    public static function with(BankTry $more, array $tries): array
    {
        $isSame = static fn (BankTry $try): bool => $try->state === BankState::Valid && $try->bankTranId === $more->bankTranId;
        $same = array_find($tries, $isSame);
        $full = $same === null ? $more : new BankTry($more->state, $more->bankTranId, $more->valId, $more->paisa, $more->currency, $more->isRisky || $same->isRisky,
            $more->cardBrand ?? $same->cardBrand, $more->feePaisa ?? $same->feePaisa, $more->at ?? $same->at);

        return self::sorted([...array_values(array_filter($tries, static fn (BankTry $try): bool => ! $isSame($try))), $full]);
    }

    /** @param array<array-key, mixed> $answer */
    public static function letIn(array $answer): void
    {
        if (($answer['APIConnect'] ?? null) !== 'DONE') {
            throw new GatewayFailed('the store was not let in');
        }
    }

    /**
     * A number the bank gave: short, and nothing but letters, digits and a few signs.
     *
     * @param  array<array-key, mixed>  $answer
     */
    public static function number(array $answer, string $field): ?string
    {
        $value = $answer[$field] ?? null;
        $value = is_int($value) ? (string) $value : $value;

        return is_string($value) && preg_match('/\A[A-Za-z0-9._-]{1,80}\z/D', $value) === 1 ? $value : null;
    }

    /** @param array<array-key, mixed> $element */
    private static function paid(array $element): BankTry
    {
        $paisa = self::paisa($element['amount'] ?? null) ?? throw new GatewayFailed('a paid try without a readable amount');
        $currency = self::currency($element);
        if ($currency === 'BDT' && isset($element['currency_amount']) && self::paisa($element['currency_amount']) !== $paisa) {
            throw new GatewayFailed('a paid try with two amounts');
        }
        $store = self::paisa($element['store_amount'] ?? null);
        $brand = is_string($element['card_brand'] ?? null) ? strtoupper(trim($element['card_brand'])) : null;

        return new BankTry(
            BankState::Valid,
            self::number($element, 'bank_tran_id') ?? throw new GatewayFailed('a paid try without a number of the bank'),
            self::number($element, 'val_id'),
            $paisa,
            $currency,
            ! in_array($element['risk_level'] ?? null, ['0', 0], true),
            in_array($brand, self::BRANDS, true) ? $brand : null,
            $store !== null && $store <= $paisa ? $paisa - $store : null,
            self::time($element),
        );
    }

    /**
     * `currency` is the one of the store, `currency_type` the one the payer was asked in. Taka only when both say so.
     *
     * @param  array<array-key, mixed>  $element
     */
    private static function currency(array $element): string
    {
        $found = [];
        foreach (['currency', 'currency_type'] as $field) {
            $word = $element[$field] ?? null;
            if (! is_string($word) || preg_match('/\A[A-Z]{3}\z/D', $word) !== 1) {
                throw new GatewayFailed('a paid try without a readable currency');
            }
            $found[] = $word;
        }

        return $found[0] !== 'BDT' ? $found[0] : $found[1];
    }

    /** From the digits as they stand: no sum is ever counted with a float. */
    private static function paisa(mixed $value): ?int
    {
        $text = is_int($value) || is_float($value) ? json_encode($value) : $value;
        if (! is_string($text) || preg_match('/\A([0-9]{1,12})(\.[0-9]{1,2})?\z/D', $text, $part) !== 1) {
            return null;
        }

        return (int) $part[1] * 100 + (int) str_pad(ltrim($part[2] ?? '', '.'), 2, '0');
    }

    private static function count(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/\A[0-9]{1,6}\z/D', $value) === 1) ? (int) $value : null;
    }

    /** @param array<array-key, mixed> $element */
    private static function time(array $element): ?CarbonImmutable
    {
        $text = $element['tran_date'] ?? null;
        if (! is_string($text) || preg_match('/\A[0-9]{4}(-[0-9]{2}){2} [0-9]{2}(:[0-9]{2}){2}\z/D', $text) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($text, self::ZONE)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<BankTry>  $tries
     * @return list<BankTry>
     */
    private static function sorted(array $tries): array
    {
        usort($tries, static fn (BankTry $a, BankTry $b): int => [$a->at?->getTimestamp() ?? 0, (string) $a->bankTranId] <=> [$b->at?->getTimestamp() ?? 0, (string) $b->bankTranId]);

        return $tries;
    }
}
