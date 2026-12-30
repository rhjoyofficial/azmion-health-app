<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use App\Models\User;
use App\Modules\Calls\Enums\CaseKind;

/** The case behind which a recording may be opened (plan-WP-16 decisions 33 and 36). The Admin module knows the cases and binds this. */
interface RecordingBasis
{
    /** Is a quality review of this consult handed out and not done? */
    public function reviewIsOpen(string $consultId): bool;

    /** Is this an open case of this consult, and one that this person works on? */
    public function isOpenFor(User $staff, string $consultId, CaseKind $kind, string $caseId): bool;

    /**
     * What became of the last request of this person for this recording, for the page of the patient's side; null: none.
     *
     * @return array{status: 'requested'|'approved'|'rejected'|'delivered'|'closed', askedAt: string}|null
     */
    public function latestOf(User $user, string $recordingId): ?array;

    /** Does an open case, an open request or an open review still need the recording? Then it is not deleted at the end of its time. */
    public function keeps(string $consultId, string $recordingId): bool;

    /** Until when the patient's side may watch again because a request was delivered, and which request; null: none. */
    public function deliveredTo(string $recordingId): ?DeliveredRequest;
}
