<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a pending family-adult invitation to a fresh number, into a fresh group with its holder, expiring in 7 days
 * (the default of accounts.invite_valid_days). The code hash is 32 placeholder bytes: a test that types the code sets
 * it with InviteCodeMac::of(id, code) after create (the hash needs the row's id).
 *
 * @extends Factory<AccountInvitation>
 */
final class AccountInvitationFactory extends Factory
{
    protected $model = AccountInvitation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $digits = fake()->unique()->numerify('#########');

        return [
            'kind' => 'family_adult',
            'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801'.$digits),
            'phone_last3' => substr($digits, -3),
            'family_group_id' => fn (): string => self::groupWithHolder(),
            'person_id' => null,
            'relationship' => null,
            'scopes' => null,
            'link_valid_until' => null,
            'invite_code_hash' => random_bytes(32),
            'invited_by' => User::factory(),
            'status' => 'pending',
            'expires_at' => CarbonImmutable::now()->addDays(7),
        ];
    }

    public function familyAdult(): static
    {
        return $this->state(fn (array $attributes) => ['kind' => 'family_adult']);
    }

    /** @param list<string> $scopes */
    public function caregiver(array $scopes = ['bookings']): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => 'caregiver', 'family_group_id' => null, 'person_id' => Person::factory(), 'scopes' => $scopes,
        ]);
    }

    /** A dependant's move to their own login: no code (the dependant's own sign-in proves the SIM), no scopes. */
    public function ownAccount(): static
    {
        return $this->state(function (array $attributes): array {
            $group = self::groupWithHolder();
            $dependant = FamilyMember::factory()->dependant()->create(['family_group_id' => $group]);

            return ['kind' => 'own_account', 'family_group_id' => $group, 'person_id' => $dependant->person_id, 'invite_code_hash' => null];
        });
    }

    private static function groupWithHolder(): string
    {
        $group = FamilyGroup::factory()->create();
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);

        return $group->id;
    }
}
