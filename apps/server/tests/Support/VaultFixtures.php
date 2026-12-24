<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;

/**
 * Fixtures of the vault tests (WP-18). A class, not Pest helper functions, so every group uses the same ones. Call boot()
 * first: the logins need the seeded roles.
 */
final class VaultFixtures
{
    /** The kinds of people who may stand before a vault, each with a person of its own (see visitor()). */
    public const array VISITORS = [
        'own', 'family manager', 'caregiver with vault_all', 'caregiver with other scopes', 'adult with a family share',
        'adult without a share', 'doctor', 'supervisor', 'stranger',
    ];

    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        return AccessFixtures::boot($at);
    }

    /**
     * Somebody of this kind, and the person whose vault they stand before.
     *
     * @return array{0: User, 1: Person}
     */
    public static function visitor(string $kind): array
    {
        [$owner, $person] = PeopleFixtures::patient();

        return match ($kind) {
            'own' => [$owner, $person],
            'family manager' => [$owner, PeopleFixtures::dependant(PeopleFixtures::group($person))],
            'caregiver with vault_all' => [ActingFor::asCaregiver($person, ['vault_all']), $person],
            'caregiver with other scopes' => [ActingFor::asCaregiver($person, ['consults', 'prescriptions', 'act_for']), $person],
            'adult with a family share' => [self::adultBeside($person, ['vault_all']), $person],
            'adult without a share' => [self::adultBeside($person, []), $person],
            'doctor' => [self::doctor()[0], $person],
            'supervisor' => [FactorsFixtures::user(['SUP']), $person],
            'stranger' => [PeopleFixtures::patient('Kamal Hossain')[0], $person],
        };
    }

    /** An active upload of the person. @param array<string, mixed> $values */
    public static function item(Person $person, array $values = []): VaultItem
    {
        return VaultItem::factory()->create($values + ['person_id' => $person->id]);
    }

    /**
     * A doctor of the directory with a login that holds DOC.
     *
     * @return array{0: User, 1: string} the login and the `doctors` id
     */
    public static function doctor(string $status = 'approved'): array
    {
        $user = FactorsFixtures::user(['DOC']);

        return [$user, Doctor::factory()->create(['user_id' => $user->id, 'status' => $status, 'is_bookable' => $status === 'approved'])->id];
    }

    /** A share of this item with a doctor, by the one writer of grants; for a day when no end is given. */
    public static function shareWithDoctor(VaultItem $item, string $doctorId, ?CarbonImmutable $until = null): string
    {
        $actor = User::query()->findOrFail($item->uploaded_by);
        $grant = app(GrantAccess::class)->handle($actor, $item->person_id, 'doctor_share', 'doctor', $doctorId, Scope::VaultItem,
            validUntil: $until ?? CarbonImmutable::now()->addDay(), itemType: 'vault_item', itemId: $item->id);
        app()->forgetScopedInstances();

        return $grant->id;
    }

    /** The item hidden from everyone, or from one login. */
    public static function hide(VaultItem $item, ?User $from = null): void
    {
        PrivacyRule::factory()->create([
            'person_id' => $item->person_id, 'item_type' => 'vault_item', 'item_id' => $item->id, 'hidden_from_user_id' => $from?->id,
        ]);
        app()->forgetScopedInstances();
    }

    /** @param list<string> $scopes */
    private static function adultBeside(Person $person, array $scopes): User
    {
        [$adult, $adultPerson] = PeopleFixtures::patient('Salma Akter');
        PeopleFixtures::adult(PeopleFixtures::group($person), $adultPerson, manages: false);
        PeopleFixtures::share($person, $adult, $scopes);

        return $adult;
    }
}
