<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Notify\NotificationLink;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\Moves\StayOffer;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The young person stays in the family they were a dependant of, as an adult and with their own consent to the family text
 * (plan-WP-08 decision 38). The row gives no right over the dependants (lead, 23 Dec 2026) and opens nothing to anybody: what
 * they share back is the sharing page, which comes next.
 */
final class StayInFamily
{
    public function __construct(
        private readonly Families $families,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly SecondStepLock $logins,
        private readonly StillSignedIn $signedIn,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<array-key, mixed>  $ticks
     * @param  array<array-key, mixed>  $versions
     * @param  string|null  $shownLocale  the language of the text that was ticked; null: no text was sent, and no version either
     * @return Person the own person, whose sharing page is next
     */
    public function handle(User $youngPerson, array $ticks, array $versions, ?string $shownLocale): Person
    {
        $seen = StayOffer::of($youngPerson) ?? throw new NotFoundHttpException;
        $this->consent->assertTicked($this->consent->current(AcceptInvitation::MEMBERSHIP), $ticks, $versions);

        return DB::transaction(function () use ($youngPerson, $seen, $versions, $shownLocale): Person {
            $this->families->lock($seen->group->id);
            $this->families->ownPerson($youngPerson);
            Person::query()->whereKey($seen->person->id)->lock('for key share')->firstOrFail();
            $users = array_unique([$youngPerson->id, ...$this->families->adultUserIds($seen->group->id)]);
            sort($users);
            foreach ($users as $userId) {
                $this->logins->lockUser($userId);
            }
            $this->signedIn->assert($youngPerson->id);
            // Once more under the locks: a second press, or a family that ended, finds no offer.
            $offer = StayOffer::of($youngPerson) ?? throw new NotFoundHttpException;
            // Again and held: a text published since the ticks were checked is not the one that was read.
            $membership = $this->consent->held($shownLocale, AcceptInvitation::MEMBERSHIP)->firstOrFail();
            ConsentRows::assertVersion($membership, $versions);

            $now = $this->clock->now();
            $row = $this->families->mapped(fn (): FamilyMember => FamilyMember::query()->create([
                'family_group_id' => $offer->group->id, 'person_id' => $offer->person->id, 'member_role' => 'adult', 'relationship' => $offer->relationship,
                'can_manage_dependants' => false, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]));
            $this->audit->audit('family_member.added', $row, after: ['member_role' => 'adult', 'relationship' => $offer->relationship]);
            $this->record->handle($offer->person->id, $membership, 'given', 'in_app_tick', 'family', $youngPerson);
            $holder = User::query()->find($offer->group->holder_user_id);
            if ($holder !== null) {
                AccountNotices::sendAfterCommit($holder, 'accounts.invitation_accepted', ['name' => $offer->person->display_name], new NotificationLink('family_member', $row->id), $offer->person->id);
            }
            $this->families->syncRoles($offer->group->id);

            return $offer->person;
        }, 2);
    }
}
