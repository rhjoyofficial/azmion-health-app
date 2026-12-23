<?php

declare(strict_types=1);

use App\Core\People\Contracts\SwitchedOffPeople;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DutyFacts;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * What a later module may ask Accounts with an id and gets as plain values (plan-WP-08 decisions 3 and 51, Interfaces 20):
 * who answers for a person, the facts a duty doctor needs, the birth date of the danger check, and "is this person off".
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('names the managers of a person by id: the own login, else every live manager with an active login', function (): void {
    [$holder, $holderPerson, $group, $child] = RightsFixtures::family();
    [$second, $secondPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $secondPerson);
    [$plain, $plainPerson] = PeopleFixtures::patient('Plain Adult');
    PeopleFixtures::adult($group, $plainPerson, manages: false);
    $families = app(Families::class);
    $ids = fn (string $id): array => array_map(fn (User $user): string => $user->id, $families->managersOfId($id));

    expect($ids($holderPerson->id))->toBe([$holder->id])
        ->and($ids($child->id))->toEqualCanonicalizing([$holder->id, $second->id])
        ->and($ids(strtoupper($child->id)))->toHaveCount(2)
        ->and($ids((string) Str::uuid7()))->toBe([])
        ->and($ids('not-an-id'))->toBe([]);

    // A manager who is off answers for nobody else; the login of an off person is still found for the notices about it.
    DeletionFixtures::off($secondPerson);
    expect($ids($child->id))->toBe([$holder->id])
        ->and($ids($secondPerson->id))->toBe([$second->id]);

    DB::table('persons')->where('id', $child->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect($ids($child->id))->toBe([]);
});

it('gives a duty doctor the name, birth date, sex, phone and login of a person, also of one who is switched off', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali', '1980-02-29');
    [, , , $child] = RightsFixtures::family('Rahima Begum', 'Tuni');
    $facts = fn (string $id): ?DutyFacts => app(PersonFacts::class)->forDuty($id);

    $own = $facts($person->id);
    expect($own)->toBeInstanceOf(DutyFacts::class)
        ->and($own?->name)->toBe('Karim Ali')
        ->and($own?->birthDate?->format('Y-m-d'))->toBe('1980-02-29')
        ->and($own?->sex)->toBe($person->sex)
        ->and($own?->phone)->toBe($user->phone_enc)
        ->and($own?->loginId)->toBe($user->id);

    $dependant = $facts($child->id);
    expect($dependant?->name)->toBe('Tuni')->and($dependant?->phone)->toBeNull()->and($dependant?->loginId)->toBeNull();

    DeletionFixtures::off($person);
    expect($facts($person->id)?->phone)->toBe($user->phone_enc);

    DB::table('persons')->where('id', $child->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect($facts($child->id))->toBeNull()
        ->and($facts((string) Str::uuid7()))->toBeNull()
        ->and($facts('*'))->toBeNull();
});

it('gives the birth date alone, and null for an erased or unknown person or one without a date', function (): void {
    [, $person] = PeopleFixtures::patient('Karim Ali', '1980-02-29');
    $facts = app(PersonFacts::class);

    expect($facts->birthDate($person->id)?->format('Y-m-d'))->toBe('1980-02-29')
        ->and($facts->birthDate((string) Str::uuid7()))->toBeNull()
        ->and($facts->birthDate(''))->toBeNull();
    DeletionFixtures::off($person);
    expect(app(PersonFacts::class)->birthDate($person->id)?->format('Y-m-d'))->toBe('1980-02-29');
    DB::table('persons')->where('id', $person->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect(app(PersonFacts::class)->birthDate($person->id))->toBeNull();
});

it('hands out no model and is made anew for each request', function (): void {
    $class = new ReflectionClass(DutyFacts::class);
    expect($class->isFinal() && $class->isReadOnly())->toBeTrue()
        ->and(array_map(fn (ReflectionProperty $property): string => $property->getName(), $class->getProperties()))->toBe(['name', 'birthDate', 'sex', 'phone', 'loginId']);

    $first = app(PersonFacts::class);
    expect(app(PersonFacts::class))->toBe($first);
    app()->forgetScopedInstances();
    expect(app(PersonFacts::class))->not->toBe($first);
});

it('says who is switched off, one by one and as SQL for a list', function (): void {
    [, $on] = PeopleFixtures::patient('Karim Ali');
    [, $asked] = PeopleFixtures::patient('Salma Khatun');
    DeletionFixtures::asked($asked, $asked->user()->firstOrFail());
    [, $off] = PeopleFixtures::patient('Nasrin Akter');
    $request = DeletionFixtures::off($off);
    $people = app(SwitchedOffPeople::class);

    expect($people)->toBeInstanceOf(SwitchedOff::class)
        ->and($people->isOff($off->id))->toBeTrue()
        ->and($people->isOff(strtoupper($off->id)))->toBeTrue()
        ->and($people->isOff($on->id))->toBeFalse()
        ->and($people->isOff($asked->id))->toBeFalse()
        ->and($people->isOff((string) Str::uuid7()))->toBeFalse()
        ->and($people->isOff('not-an-id'))->toBeFalse()
        ->and(Person::query()->whereRaw(SwitchedOff::sql('persons.id'))->pluck('id')->all())->toBe([$off->id]);

    // Read at every call: whoever comes back is on at once.
    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'cancelled']);
    expect($people->isOff($off->id))->toBeFalse();
});
