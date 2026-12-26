<?php

declare(strict_types=1);

use App\Modules\Accounts\Enums\PhoneOf;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\WhoToCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Whom the office calls about a person (plan-WP-12 decisions 31 and 46): the person's own login, else a manager of the family,
 * else who booked while that right still stands.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
});

/** @return array{0: string, 1: PhoneOf, 2: string|null}|null */
function wtcAsk(string $personId, string $bookerId, ?string $consultId = null): ?array
{
    app()->forgetScopedInstances();
    $found = app(WhoToCall::class)->of(['one' => ['person' => $personId, 'booker' => $bookerId, 'consult' => $consultId]])['one'] ?? null;

    return $found === null ? null : [$found['phone'], $found['of'], $found['name']];
}

it('calls the person on their own phone, whoever booked', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);

    expect(wtcAsk($this->person->id, $caregiver->id))->toBe([(string) $this->user->phone_enc, PhoneOf::Patient, 'Rahima Begum']);
});

it('calls a manager of the family about a child, the holder first', function (): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    [$uncle, $adult] = PeopleFixtures::patient('Uncle');
    PeopleFixtures::adult($group, $adult);

    expect(wtcAsk($child->id, $uncle->id))->toBe([(string) $this->user->phone_enc, PhoneOf::Manager, 'Rahima Begum']);
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
    expect(wtcAsk($child->id, $uncle->id))->toBe([(string) $uncle->phone_enc, PhoneOf::Manager, 'Uncle']);
});

it('calls who booked only while that right still stands', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
    expect(wtcAsk($this->person->id, $caregiver->id))->toBe([(string) $caregiver->phone_enc, PhoneOf::Booker, 'Karim Uddin']);

    DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()->subMinute()]);
    expect(wtcAsk($this->person->id, $caregiver->id))->toBeNull();
});

it('does not call a caregiver about a consult that is hidden from them', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
    [$hidden, $other] = [(string) Str::uuid7(), (string) Str::uuid7()];
    PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => 'consult', 'item_id' => $hidden, 'hidden_from_user_id' => $caregiver->id]);

    expect(wtcAsk($this->person->id, $caregiver->id, $hidden))->toBeNull()
        ->and(wtcAsk($this->person->id, $caregiver->id, $other)[1] ?? null)->toBe(PhoneOf::Booker);
});

it('asks for five people as often as for one', function (): void {
    $count = function (int $people): int {
        $bookers = [];
        for ($i = 0; $i < $people; $i++) {
            [$user, $person] = PeopleFixtures::patient();
            $bookers[$person->id] = ['person' => $person->id, 'booker' => $user->id, 'consult' => null];
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(app(WhoToCall::class)->of($bookers))->toHaveCount($people);

        return count(DB::getQueryLog());
    };

    expect($count(5))->toBe($count(1));
});
