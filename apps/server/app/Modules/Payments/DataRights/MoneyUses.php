<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** A basket is something the patient's side did. Money on its way and money that is owed keep the record; a balance in the wallet does not. */
final class MoneyUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [['checkouts baskets WHERE baskets.person_id = persons.id', 'baskets.created_at']];
    }

    public function open(): array
    {
        return [
            "payments paid JOIN checkouts baskets ON baskets.id = paid.checkout_id WHERE baskets.person_id = persons.id AND paid.status IN ('initiated', 'pending', 'on_hold')",
            "refunds back JOIN checkouts baskets ON baskets.id = back.checkout_id WHERE baskets.person_id = persons.id AND back.status NOT IN ('succeeded', 'rejected')
                AND NOT EXISTS (SELECT 1 FROM refunds again WHERE again.retry_of_id = back.id)",
            "patient_dues dues WHERE dues.person_id = persons.id AND dues.status = 'open'",
        ];
    }
}
