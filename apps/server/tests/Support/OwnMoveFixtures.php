<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Fixtures of the own-account move (plan-WP-08 decision 38, part F3). The clock of the tests stands on 15 Jan 2027, the own-account age is 16. */
final class OwnMoveFixtures
{
    /** Sixteen years and some months old on the first day of the tests. */
    public const string BIRTH = '2010-05-01';

    /**
     * Karim holds a family with Farid, who is at the own-account age. English pages, so the words can be read.
     *
     * @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person}
     */
    public static function family(string $birthDate = self::BIRTH): array
    {
        [$user, $holder] = PeopleFixtures::patient('Karim Ali');
        self::english($user);
        $group = PeopleFixtures::group($holder, max: 6);
        $child = PeopleFixtures::dependant($group, 'Farid', $birthDate, 'son');
        // The parent gave both sign-up consents for the child.
        FlowsFixtures::consent($user, $child->id);

        return [$user->refresh(), $holder, $group, $child];
    }

    /** A second adult of the family who manages its dependants. @return array{0: User, 1: Person} */
    public static function manager(FamilyGroup $group, string $name = 'Salma Ali'): array
    {
        [$user, $person] = PeopleFixtures::patient($name);
        self::english($user);
        PeopleFixtures::adult($group, $person);

        return [$user->refresh(), $person];
    }

    /** The young person's own login, just signed up and empty. @return array{0: User, 1: Person} */
    public static function young(string $birthDate = self::BIRTH): array
    {
        [$user, $person] = PeopleFixtures::patient('Farid Ali', $birthDate);
        self::english($user);

        return [$user->refresh(), $person];
    }

    /** Starts the move on the website, as the form sends it. */
    public static function start(User $by, Person $child, string $phone, bool $stepUp = true): TestResponse
    {
        PeopleFixtures::web($by, $stepUp);

        return PeopleFixtures::form('post', "/app/people/{$child->id}/own-account", ['phone' => $phone, 'confirmed' => true], "/app/people/{$child->id}/own-account");
    }

    /** A move that is started and waits. */
    public static function started(User $by, Person $child, User $young): AccountInvitation
    {
        self::start($by, $child, (string) $young->phone_enc)->assertStatus(303)->assertSessionHasNoErrors();

        return self::pending($child);
    }

    public static function pending(Person $child): AccountInvitation
    {
        return AccountInvitation::query()->where('kind', 'own_account')->where('person_id', $child->id)->where('status', 'pending')->sole();
    }

    /** Accepts on the website, as the card of the invitations page sends it. @param array<string, mixed> $change */
    public static function accept(User $young, AccountInvitation $move, array $change = []): TestResponse
    {
        PeopleFixtures::web($young);

        return PeopleFixtures::form('post', "/app/invitations/{$move->id}/accept", array_replace([
            'code' => null, 'ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'en',
        ], $change), '/app/invitations');
    }

    /** Everything a refused accept must leave as it was: both people, the family, the consents, the grants and the move. @return array<string, mixed> */
    public static function state(): array
    {
        $rows = fn (string $table, array $columns): string => DB::table($table)->orderBy('id')->get($columns)->toJson();

        return [
            'people' => $rows('persons', ['id', 'user_id', 'display_name', 'birth_date', 'own_account_moved_at', 'deleted_at', 'erased_at']),
            'members' => $rows('family_members', ['id', 'person_id', 'member_role', 'left_at']),
            'consents' => DB::table('consent_records')->count(),
            'grants' => $rows('access_grants', ['id', 'revoked_at']),
            'links' => $rows('caregiver_links', ['id', 'status']),
            'moves' => $rows('account_invitations', ['id', 'status', 'accepted_user_id']),
            'log' => DB::table('deletion_logs')->count(),
        ];
    }

    /** The reason of the last refusal, as operations read it in the audit trail. */
    public static function refusedFor(): ?string
    {
        $rows = AccessFixtures::audits('own_account_move.refused');

        return $rows === [] ? null : (string) data_get($rows[count($rows) - 1], 'reason');
    }

    private static function english(User $user): void
    {
        DB::table('users')->where('id', $user->id)->update(['locale' => 'en']);
    }
}
