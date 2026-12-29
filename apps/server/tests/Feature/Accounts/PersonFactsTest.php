<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\ConsultPerson;
use App\Modules\Accounts\Support\PersonFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

// What the page of a call may know of the person the consult is about (plan-WP-16 decision 8): name, birth date and sex, no number.

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('gives name, birth date and sex and nothing else, and null for an erased or unknown person', function (): void {
    [, $person] = PeopleFixtures::patient('Karim Ali', '1980-02-29');
    $facts = app(PersonFacts::class);

    $own = $facts->forConsult($person->id);
    expect($own)->toBeInstanceOf(ConsultPerson::class)
        ->and($own?->name)->toBe('Karim Ali')
        ->and($own?->birthDate?->format('Y-m-d'))->toBe('1980-02-29')
        ->and($own?->sex)->toBe($person->sex)
        ->and(array_keys(get_object_vars($own)))->toBe(['name', 'birthDate', 'sex'])
        ->and($facts->forConsult((string) Str::uuid7()))->toBeNull()
        ->and($facts->forConsult('*'))->toBeNull();

    DB::table('persons')->where('id', $person->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect($facts->forConsult($person->id))->toBeNull();
});
