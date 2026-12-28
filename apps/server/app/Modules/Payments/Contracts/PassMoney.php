<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * The money side of giving a patient to another doctor (plan-WP-13 decision 32). WP-19 calls it inside its own transaction and in our
 * lock order. Built in 13b; until then nothing binds it.
 */
interface PassMoney
{
    /** @return array{old_taka: int, new_taka: int, difference_taka: int, wallet_taka: int, due_allowed: bool} */
    public function offer(string $interventionId): array;

    /** @param 'pay_now'|'due' $how */
    public function settle(string $interventionId, string $how): void;

    /** The cheaper doctor: what is too much goes back, the open due of this booking first, the rest into the wallet. */
    public function credit(string $interventionId): void;

    /** The offer ran out. */
    public function lapse(string $interventionId): void;
}
