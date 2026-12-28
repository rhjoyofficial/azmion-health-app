<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Support\TimeOrder;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Patients who are ready to book, for the tests of WP-12. Every row goes to the default connection, so a race test can commit
 * it. A class, not Pest helper functions, so every test file can use it (CLAUDE.md trap).
 */
final class BookingFixtures
{
    /** The price CalendarFixtures::doctor() asks. */
    public const int FEE = 500;

    /** What a website needs before it may sell a time: the sign-up text and a published list of danger signs. */
    public static function shop(): void
    {
        (new ConsentDocumentSeeder)->run();
        RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
    }

    /**
     * A patient with a login, the consent of today and a home inside the area we serve. No role: an Action asks for none.
     *
     * @return array{0: User, 1: Person}
     */
    public static function patient(): array
    {
        $person = Person::factory()->create(['upazila_id' => self::upazila()]);
        $user = User::query()->findOrFail($person->user_id);
        FlowsFixtures::consent($user, $person->id);

        return [$user, $person->refresh()];
    }

    /** A child in the family this person holds. The consent of a child is given by the parent. */
    public static function child(Person $holder): Person
    {
        $user = User::query()->findOrFail($holder->user_id);
        $group = FamilyGroup::query()->where('holder_user_id', $holder->user_id)->first();
        if ($group === null) {
            $group = FamilyGroup::factory()->create(['holder_user_id' => $holder->user_id]);
            FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        }
        $child = Person::factory()->dependant()->create(['upazila_id' => $holder->upazila_id, 'created_by' => $holder->user_id]);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id]);
        FlowsFixtures::consent($user, $child->id);

        return $child->refresh();
    }

    public static function upazila(bool $covered = true): string
    {
        $id = RuleSetFixtures::upazila();
        DB::table('areas')->where('id', $id)->update(['in_coverage' => $covered]);

        return $id;
    }

    /** A patient who can sign in on the website and in the app: the role, the name, the consent, a home inside the area. @return array{0: User, 1: Person} */
    public static function signedUp(): array
    {
        [$user, $person] = PeopleFixtures::patient();
        DB::table('persons')->where('id', $person->id)->update(['upazila_id' => self::upazila()]);

        return [$user, $person->refresh()];
    }

    /**
     * A login that cares for this person with exactly these scopes. $text: the version of the text the link was agreed to with;
     * the first one says nothing of the form and the recording; null: no consent was kept.
     *
     * @param  list<string>  $scopes
     */
    public static function caregiver(Person $person, array $scopes, ?int $text = 2, ?User $invitedBy = null): User
    {
        [$user] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
        $link = CaregiverLink::factory()->active()->create(['person_id' => $person->id, 'caregiver_user_id' => $user->id, 'invited_by' => $invitedBy->id ?? $person->user_id]);
        foreach ($scopes as $scope) {
            AccessGrant::factory()->create([
                'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $user->id, 'scope' => $scope, 'source' => 'caregiver_link',
                'caregiver_link_id' => $link->id, 'valid_from' => now()->subMinute(), 'granted_by' => $link->invited_by,
            ]);
        }
        if ($text !== null) {
            self::agreed($link, $text);
        }
        PeopleFixtures::sync(Person::query()->where('user_id', $user->id)->sole());

        return $user->refresh();
    }

    /** The consent of the person's side for this link, on this version of the text. */
    public static function agreed(CaregiverLink $link, int $version): void
    {
        DB::table('consent_records')->insert([
            'person_id' => $link->person_id, 'given_by_user_id' => $link->invited_by, 'method' => 'in_app_tick', 'action' => 'given',
            'consent_document_id' => DB::table('consent_documents')->where(['key' => 'caregiver_link', 'version' => $version, 'locale' => 'en'])->value('id'),
            'context' => 'caregiver_link', 'target_type' => 'caregiver_link', 'target_id' => $link->id, 'recorded_at' => now(),
        ]);
    }

    /** A free time of this doctor, Dhaka wall clock. */
    public static function slot(string $doctorId, string $start, int $minutes = 30, string $modes = '{video,audio}'): string
    {
        $at = DhakaTime::fromDhaka($start);

        return (string) DB::table('slots')->insertGetId([
            'doctor_id' => $doctorId, 'speciality_id' => CalendarFixtures::primary($doctorId), 'starts_at' => $at->format('Y-m-d H:i:sP'),
            'ends_at' => $at->addMinutes($minutes)->format('Y-m-d H:i:sP'), 'modes' => $modes, 'status' => 'open', 'release_to' => 'open',
        ]);
    }

    /** "None of these signs", said a moment ago by this login for this person. */
    public static function clearCheck(User $user, string $personId): string
    {
        return DangerSignCheck::factory()->create([
            'person_id' => $personId, 'checked_by_user_id' => $user->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
            'created_at' => now(),
        ])->id;
    }

    /** @param  array<string, mixed>  $values  arguments of TimeOrder by name */
    public static function order(User $user, string $personId, string $slotId, array $values = []): TimeOrder
    {
        return new TimeOrder(...['slotId' => $slotId, 'mode' => 'video', 'feeShownTaka' => self::FEE,
            'dangerCheckId' => array_key_exists('dangerCheckId', $values) ? $values['dangerCheckId'] : self::clearCheck($user, $personId), ...$values]);
    }

    /** A booking that holds this time and waits for its payment, made by the Action itself. */
    public static function held(User $user, string $personId, string $slotId): Booking
    {
        return app(BookConsult::class)->handle($user, $personId, self::order($user, $personId, $slotId));
    }

    /** @return array{0: string, 1: string|null, 2: string} [booking status, refund reason, consult status] */
    public static function state(string $bookingId): array
    {
        $row = DB::table('bookings as b')->join('consults as c', 'c.booking_id', '=', 'b.id')->where('b.id', $bookingId)
            ->first(['b.status', 'b.refund_reason', 'c.status as consult']);

        return [$row->status, $row->refund_reason, $row->consult];
    }
}
