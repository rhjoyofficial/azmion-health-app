<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What the Doctors module has to know about the money of a doctor before it touches the account (plan-WP-13 decision 39, plan-WP-11 decision 23). */
interface DoctorPayouts
{
    /** A request that waits, that was agreed, or that lies in a batch the bank has not paid: the account is still needed. */
    public function isUnderWay(string $doctorId): bool;

    /** Something under way, or money on the balance that was not asked for yet: whoever takes the account away takes the way to be paid away. */
    public function isOwedMoney(string $doctorId): bool;

    /** The number and the second step of the login were both changed, and finance has not spoken to the doctor yet: no new account until then. */
    public function isStoppedAfterRecovery(string $doctorId): bool;

    /** The working data of the doctor goes now: a new account that still waits for its second person goes with it. */
    public function forgetAskedAccount(string $doctorId): void;
}
