<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;

/** The one move of a dependant that waits, as the managers of the child see it (plan-WP-08 decision 38). It only reads. */
final class PendingMove
{
    public function __construct(private readonly OwnAccountWait $wait, private readonly Clock $clock) {}

    /** @return array{invitationId: string, phoneMasked: string, startedBy: string, startedAt: string, acceptFrom: string|null, expiresAt: string, cancelUrl: string}|null */
    public function forPage(string $personId, string $url): ?array
    {
        $move = AccountInvitation::query()->where('kind', 'own_account')->where('person_id', $personId)->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->first();
        if ($move === null) {
            return null;
        }

        return [
            'invitationId' => $move->id,
            'phoneMasked' => '*******'.$move->phone_last3,
            'startedBy' => (string) Person::query()->where('user_id', $move->invited_by)->value('display_name'),
            'startedAt' => PeopleLists::iso($move->created_at),
            'acceptFrom' => $this->from($move),
            'expiresAt' => PeopleLists::iso($move->expires_at),
            'cancelUrl' => "{$url}/{$move->id}",
        ];
    }

    /** From when the move can be accepted, as the pages take it; null: at once. */
    public function from(AccountInvitation $move): ?string
    {
        $from = $this->wait->acceptFrom($move);

        return $from === null ? null : PeopleLists::iso($from);
    }

    /** How many days a move would wait that this manager starts now. */
    public function waitDays(User $viewer, string $personId): int
    {
        $groupId = FamilyMember::query()->where('person_id', $personId)->where('member_role', 'dependant')->whereNull('left_at')->value('family_group_id');

        return $groupId === null ? 0 : $this->wait->daysFor((string) $groupId, $viewer->id);
    }
}
