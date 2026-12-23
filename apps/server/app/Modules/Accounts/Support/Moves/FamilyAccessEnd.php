<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Actions\Caregivers\InviteCaregiver;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\ConsentTarget;
use App\Modules\Accounts\Support\PersonAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ends what the family had opened on a record that is handed to its young person (plan-WP-08 decision 38): the family
 * shares, the caregiver links with their grants and consents, and the invitations of caregivers that still wait. What a
 * doctor was given stays, as after every change of who answers for a person. Under the locks of the accept.
 */
final class FamilyAccessEnd
{
    private const string REASON = 'own_account_move';

    public function __construct(
        private readonly CaregiverLinks $links,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly PersonAccess $access,
        private readonly RevokeAccess $revoke,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return list<string> the logins of the caregivers who can lose their role by it, to be locked before end() */
    public function caregiversOf(string $personId): array
    {
        return array_values(self::open($personId)->pluck('caregiver_user_id')->map(strval(...))->unique()->all());
    }

    /** @param  list<User>  $caregivers  the users of caregiversOf() */
    public function end(User $youngPerson, Person $child, array $caregivers): void
    {
        // The record is the young person's since a moment ago: what was read before that says nobody of them.
        $this->access->forget();
        $now = $this->clock->now();
        foreach (self::open($child->id)->orderBy('id')->lockForUpdate()->get() as $link) {
            $before = $link->status;
            $link->forceFill(['status' => 'revoked', 'revoked_at' => $now, 'ended_by' => $youngPerson->id, 'updated_at' => $now])->save();
            $this->audit->audit('caregiver_link.ended', $link, before: ['status' => $before], after: ['status' => 'revoked', 'ended_by' => $youngPerson->id], reason: self::REASON);
            $this->links->close($youngPerson, $link, 'link_ended');
            $document = $this->consent->held(null, InviteCaregiver::CONSENT)->firstOrFail();
            $this->record->handle($child->id, $document, 'withdrawn', 'in_app_tick', 'caregiver_link', $youngPerson, target: new ConsentTarget('caregiver_link', (string) $link->id));
        }
        foreach ($caregivers as $caregiver) {
            $values = ['caregiver' => (string) Person::query()->where('user_id', $caregiver->id)->value('display_name'), 'name' => $child->display_name];
            AccountNotices::sendAfterCommit($caregiver, 'accounts.caregiver_link_ended', $values, personId: $child->id);
        }
        foreach (AccessGrant::query()->where('person_id', $child->id)->whereIn('source', ['family_share', 'caregiver_link'])->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get() as $grant) {
            $this->revoke->handle($youngPerson, $grant, self::REASON);
        }
        foreach (AccountInvitation::query()->where('person_id', $child->id)->where('kind', 'caregiver')->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $sent) {
            $sent->forceFill(['status' => 'cancelled', 'updated_at' => $now])->save();
            $this->audit->audit('invitation.cancelled', $sent, before: ['status' => 'pending'], after: ['status' => 'cancelled'], reason: self::REASON);
        }
    }

    /** @return Builder<CaregiverLink> */
    private static function open(string $personId): Builder
    {
        return CaregiverLink::query()->where('person_id', $personId)->whereIn('status', ['invited', 'active']);
    }
}
