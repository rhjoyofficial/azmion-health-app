<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Perks\Models\BionicCustomer;
use App\Modules\Perks\Models\BionicLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a live link of a fresh patient login to a fresh shop customer, with the patient's own given bionic_link
 * consent (the database refuses any other consent).
 *
 * @extends Factory<BionicLink>
 */
final class BionicLinkFactory extends Factory
{
    protected $model = BionicLink::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'bionic_customer_id' => BionicCustomer::factory(),
            'consent_record_id' => fn (array $attributes): string => self::linkConsentFor((string) $attributes['user_id']),
            'linked_at' => CarbonImmutable::now(),
        ];
    }

    /** A given bionic_link consent of the login's own person (made when the login has no person yet). */
    public static function linkConsentFor(string $userId): string
    {
        $person = Person::query()->where('user_id', $userId)->value('id')
            ?? Person::factory()->create(['user_id' => $userId])->getKey();

        return (string) ConsentRecord::factory()->create([
            'person_id' => $person,
            'given_by_user_id' => $userId,
            'context' => 'bionic_link',
            'action' => 'given',
        ])->getKey();
    }
}
