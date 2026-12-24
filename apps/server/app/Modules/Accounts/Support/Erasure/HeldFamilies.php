<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Audit\AuditActorReader;
use App\Modules\Accounts\Models\FamilyMember;

/**
 * The families a person holds or once held. Such a family may carry their first name, also one they had before their name
 * was corrected, and nothing else here knows a former name (review W8F2, M3). Who made a family is its first member; whoever
 * got it later stands in the audit trail, because a member row does not say that somebody was the holder once.
 */
final class HeldFamilies
{
    public function __construct(private readonly AuditActorReader $trail) {}

    /** @return list<string> */
    public function of(string $personId): array
    {
        $held = [];
        foreach (FamilyMember::query()->where('person_id', $personId)->where('member_role', '<>', 'dependant')->orderBy('id')->get() as $row) {
            $groupId = (string) $row->family_group_id;
            $first = FamilyMember::query()->where('family_group_id', $groupId)->orderBy('joined_at')->orderBy('id')->value('id');
            if ($row->member_role === 'holder' || $first === $row->id
                || $this->trail->countWritten('family_groups', $groupId, 'family_group.holder_transferred', 'holder_member_id', $row->id) > 0) {
                $held[$groupId] = $groupId;
            }
        }

        return array_values($held);
    }
}
