<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** The doctors as those who get money (plan-WP-13 decisions 38 to 40). The Doctors module binds it; it owns the row and the account in it. */
interface DoctorPayees
{
    /** The doctor of this login. Null: the login is no doctor. */
    public function doctorOf(string $userId): ?string;

    /**
     * @param  array<array-key, string>  $doctorIds
     * @return array<string, DoctorPayee> by doctor, without a lock
     */
    public function of(array $doctorIds): array;

    /** @return list<string> doctors who have left and whose account is still here, by id: what they are owed may not be paid yet */
    public function left(): array;

    /**
     * Holds the rows of these doctors, one after the other by id, before the request, the batch and the balance. Whoever changes an account or
     * stops the payouts of a doctor writes the same row, so a batch sees the state of before or of after, never half of each.
     *
     * @param  array<array-key, string>  $doctorIds
     * @return array<string, DoctorPayee> by doctor, read under the lock
     */
    public function lock(array $doctorIds): array;

    /** Has this doctor left, and is the working data still here? Once it was removed no account may be written again. Asked under lock(). */
    public function hasWorkingData(string $doctorId): bool;

    /**
     * The new account of a doctor who has left, after two people of ours agreed (LeftAccount). Inside the transaction that called lock(). The
     * waiting time of a new account starts, and the doctor is told on every way we have.
     */
    public function changeAccountOfOneWhoLeft(string $doctorId, PayoutAccount $account): void;
}
