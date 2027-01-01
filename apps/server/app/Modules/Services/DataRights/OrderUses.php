<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** Orders at a partner and claims at an insurer. */
final class OrderUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['service_orders orders WHERE orders.person_id = persons.id', 'greatest(orders.created_at, orders.scheduled_for)'],
            ['insurance_claims claims WHERE claims.person_id = persons.id', 'claims.created_at'],
        ];
    }

    public function open(): array
    {
        return [
            "service_orders orders WHERE orders.person_id = persons.id AND (orders.status IN ('requested', 'accepted', 'scheduled', 'in_progress')
                OR (orders.refund_bp > 0 AND orders.refund_decided_at IS NOT NULL AND orders.refund_settled_at IS NULL))",
            "insurance_claims claims WHERE claims.person_id = persons.id AND claims.status IN ('submitted', 'approved', 'partly_approved')",
        ];
    }
}
