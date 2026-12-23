<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Caregivers;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\ConsentTarget;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;

/**
 * Either side ends a caregiver link, at once and without a step-up (plan-WP-08 decision 22, RL-05): the link is revoked
 * and names who ended it, the grants of this link go and no other row, the consent to share is withdrawn, the caregiver
 * role follows, the other side is told.
 */
final class EndCaregiverLink
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly CaregiverLinks $links,
        private readonly Families $families,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly SyncPatientSideRoles $roles,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $linkId): void
    {
        $seen = $this->links->find($linkId);
        $byCaregiver = $seen->caregiver_user_id === $actor->id;
        // The live link is the caregiver's right to end it, whatever became of the person or of the caregiver's role: also
        // after a dependant was removed, so that a restore finds no access the caregiver gave up (review M3, L5).
        $byCaregiver
            ? $this->guard->asCaregiverOf((string) $seen->person_id)
            : $this->guard->authorize($actor, (string) $seen->person_id, Scope::Manage);

        DB::transaction(function () use ($actor, $linkId, $byCaregiver, $seen): void {
            // The consent row below needs the person row, and an accept that lets another caregiver in takes the person and
            // then the logins: so it comes before them here too (review RW8F0, M5).
            Person::query()->whereKey($seen->person_id)->lock('for key share')->firstOrFail();
            $this->links->lockLogins($seen);
            $link = $this->links->find($linkId, lock: true);
            $person = Person::query()->findOrFail($link->person_id);
            $caregiver = User::query()->findOrFail($link->caregiver_user_id);

            $now = $this->clock->now();
            $link->forceFill(['status' => 'revoked', 'revoked_at' => $now, 'ended_by' => $actor->id, 'updated_at' => $now])->save();
            $this->audit->audit('caregiver_link.ended', $link, before: ['status' => 'active'], after: ['status' => 'revoked', 'ended_by' => $actor->id]);
            $this->links->close($actor, $link, 'link_ended');
            $document = $this->consent->held(null, InviteCaregiver::CONSENT)->firstOrFail();
            $byCaregiver
                ? $this->record->endOfLink($actor, $link, $document)
                : $this->record->handle($person->id, $document, 'withdrawn', 'in_app_tick', 'caregiver_link', $actor, target: new ConsentTarget('caregiver_link', (string) $link->id));
            $values = ['caregiver' => (string) Person::query()->where('user_id', $caregiver->id)->value('display_name'), 'name' => $person->display_name];
            foreach ($byCaregiver ? $this->families->managersOf($person) : [$caregiver] as $other) {
                AccountNotices::sendAfterCommit($other, 'accounts.caregiver_link_ended', $values, personId: $person->id);
            }
            $this->roles->handle($caregiver);
        }, 2);
    }
}
