<?php

declare(strict_types=1);

use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * The member page leads to "Ask for a correction" for the person it shows (review RW8E1-C, point e): the address names
 * that person, so words about one child are never written for another. Only a manager may ask, so only a manager gets it.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

test('a manager gets the correction address of the person on the page', function (): void {
    [$parent, $parentPerson] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($parentPerson));
    PeopleFixtures::web($parent);

    [, $props] = PeopleFixtures::page("/app/people/{$child->id}");

    expect($props['actions'])->toHaveKey('corrections', "/app/account/data-rights?person={$child->id}");
});

test('a caregiver who may read the profile gets no correction address', function (): void {
    [, $person] = PeopleFixtures::patient();
    PeopleFixtures::web(ActingFor::asCaregiver($person, ['profile']));

    [, $props] = PeopleFixtures::page("/app/people/{$person->id}");

    expect($props['actions'])->toHaveKey('corrections')
        ->and($props['actions']['corrections'])->toBeNull();
});
