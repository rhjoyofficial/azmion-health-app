<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;

/**
 * What a withdrawal of the required sign-up tick asks of the data-rights side (plan-WP-08 decisions 24 and 29, lead G4,
 * C-02): withdrawing tick 1 asks to close and delete the account. Both calls run INSIDE the caller's transaction, so the
 * consent row and the request are written together or not at all.
 */
interface DeletionOnWithdrawal
{
    /**
     * Opens the deletion request of this person with origin `consent_withdrawal`. An open deletion request of the person
     * is reused unchanged, never a second row.
     */
    public function open(User $actor, string $personId): void;

    /** Cancels the open deletion request of this person that a withdrawal opened; no such request is no error. */
    public function cancel(User $actor, string $personId): void;
}
