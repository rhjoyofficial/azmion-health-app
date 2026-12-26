<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;

/**
 * Writes the consent of the patient onto the consult (plan-WP-12 decision 25), the last step after Accounts wrote the row of
 * evidence, in the same transaction. A yes given again takes the place of the one before; both rows of evidence stay.
 */
final class NameConsent
{
    public function __construct(private readonly Clock $clock) {}

    /** Is this a consult of this person whose call has not begun? Read without a lock: handle() asks the same again. */
    public function canStill(string $consultId, string $personId): bool
    {
        return Consult::query()->whereKey($consultId)->where('person_id', $personId)->whereIn('status', ['pending_payment', 'waiting'])->exists();
    }

    /** False when the call has begun or the consult has ended meanwhile. */
    public function handle(string $consultId, string $personId, string $consentRecordId): bool
    {
        return Consult::query()->whereKey($consultId)->where('person_id', $personId)->whereIn('status', ['pending_payment', 'waiting'])
            ->update(['consent_record_id' => $consentRecordId, 'updated_at' => $this->clock->now()]) === 1;
    }
}
