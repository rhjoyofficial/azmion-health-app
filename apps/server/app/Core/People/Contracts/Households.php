<?php

declare(strict_types=1);

namespace App\Core\People\Contracts;

/**
 * Who belongs together (FR-FND-12, plan-WP-25 decision 21): a family that shares one phone is one household and no misuse. The Accounts
 * module answers; without it everybody lives alone.
 */
interface Households
{
    /**
     * @param  list<string>  $logins
     * @return array<string, string> login => a word for its household, the same word for all who live in one family today
     */
    public function of(array $logins): array;

    /**
     * Is one of these logins the same human, or in one family with them, today or once? By login and by phone number, because staff have
     * a second login as a patient.
     *
     * @param  list<string>  $others
     */
    public function isClose(string $login, array $others): bool;
}
