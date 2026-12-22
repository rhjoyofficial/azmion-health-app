<?php

declare(strict_types=1);

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use Tests\Support\ArrayDoctorDirectory;
use Tests\Support\ArrayDoctorWorld;
use Tests\Support\DoctorDirectoryContract;
use Tests\Support\DoctorDirectoryWorld;

/*
 * Shared base of WP-10 and WP-11 ("Shared base" item 2). The contract test must be passable before two work
 * packages build against it: here the WHOLE set runs against the reference directory kept in memory
 * (tests/Support/ArrayDoctorDirectory.php). The base has no doctor of its own; the reference world gives them.
 * The Doctors module (WP-11) runs the same set against its adapter with its own world.
 */

DoctorDirectoryContract::run('the reference directory', fn (): DoctorDirectoryWorld => new ArrayDoctorWorld);

/** The reference directory holding these doctors (name => free time as an offset from the contract's NOW, or null). */
function contractReference(array $doctors): ArrayDoctorDirectory
{
    TestClock::install(DoctorDirectoryContract::NOW);
    $directory = new ArrayDoctorDirectory(app(Clock::class));
    $number = 0;
    foreach ($doctors as $name => $offset) {
        $directory->add(ArrayDoctorWorld::profile($name, $offset === null ? null : DoctorDirectoryContract::at($offset), ++$number));
    }

    return $directory;
}

it('reference: with availableFrom, lists only doctors free on or after that day, soonest from that day first', function (): void {
    $directory = contractReference(['Aleya Khatun' => '+1 hour', 'Bimal Roy' => '+3 days', 'Chitra Das' => '+5 days', 'Dipa Sen' => null]);
    $names = fn (DoctorFilters $filters): array => array_map(fn (DoctorCard $card): string => $card->name, $directory->list($filters, 'en', null, 48)->items);

    expect($names(new DoctorFilters))->toBe(['Aleya Khatun', 'Bimal Roy', 'Chitra Das', 'Dipa Sen'])
        ->and($names(new DoctorFilters(availableFrom: DoctorDirectoryContract::at('+2 days'))))->toBe(['Bimal Roy', 'Chitra Das'])
        ->and($names(new DoctorFilters(availableFrom: DoctorDirectoryContract::at('+9 days'))))->toBe([]);
});

it('reference: a free time that is over reads as none, and that doctor goes last', function (): void {
    $directory = contractReference(['Aleya Khatun' => '-1 hour', 'Bimal Roy' => '+1 hour']);
    $page = $directory->list(new DoctorFilters, 'en', null, 48);

    expect(array_map(fn (DoctorCard $card): string => $card->name, $page->items))->toBe(['Bimal Roy', 'Aleya Khatun'])
        ->and($page->items[1]->nextFreeAt)->toBeNull();
});

it('reference: a stale cursor, whose doctors are no longer public, answers the first page and never an empty one', function (): void {
    TestClock::install(DoctorDirectoryContract::NOW);
    $directory = new ArrayDoctorDirectory(app(Clock::class));
    $profiles = array_map(fn (string $name): DoctorProfile => ArrayDoctorWorld::profile($name, null), ['Aleya Khatun', 'Bimal Roy', 'Chitra Das']);
    array_walk($profiles, fn (DoctorProfile $profile) => $directory->add($profile));
    $ids = fn (?string $cursor): array => array_map(fn (DoctorCard $card): string => $card->id, $directory->list(new DoctorFilters, 'en', $cursor, 2)->items);
    $first = [$profiles[0]->card->id, $profiles[1]->card->id];
    $next = $directory->list(new DoctorFilters, 'en', null, 2)->nextCursor;
    expect($next)->toBeString()->and($ids($next))->toBe([$profiles[2]->card->id]);

    $directory->add($profiles[2], public: false);

    expect($ids($next))->toBe($first);
});

it('reference: filters by speciality, language, sex and the fee range, and records the filters it was given', function (): void {
    $directory = contractReference(['Aleya Khatun' => null, 'Bimal Roy' => null, 'Chitra Das' => null]);
    $count = fn (DoctorFilters $filters): int => count($directory->list($filters, 'en', null, 48)->items);

    // ArrayDoctorWorld::profile(): number 1 and 3 are female, 2 is male; fees 600, 700, 800 taka.
    expect($count(new DoctorFilters(sex: 'female')))->toBe(2)
        ->and($count(new DoctorFilters(sex: 'other')))->toBe(0)
        ->and($count(new DoctorFilters(speciality: 'Cardiology')))->toBe(3)
        ->and($count(new DoctorFilters(speciality: 'Dermatology')))->toBe(0)
        ->and($count(new DoctorFilters(language: 'en')))->toBe(3)
        ->and($count(new DoctorFilters(language: 'hi')))->toBe(0)
        ->and($count(new DoctorFilters(feeMinTaka: 700)))->toBe(2)
        ->and($count(new DoctorFilters(feeMaxTaka: 700)))->toBe(2)
        ->and($count(new DoctorFilters(feeMinTaka: 650, feeMaxTaka: 750)))->toBe(1)
        ->and($directory->received)->toHaveCount(9)
        ->and($directory->received[8]->feeMinTaka)->toBe(650);
});

it('reference: offers in options only what its public doctors use, and can be bound in place of the default', function (): void {
    $directory = contractReference(['Aleya Khatun' => null]);
    $directory->add(ArrayDoctorWorld::profile('Hidden Doctor', null, 2), public: false);
    app()->instance(PublicDoctorDirectory::class, $directory);

    $options = app(PublicDoctorDirectory::class)->options('en');

    expect($options->specialities)->toBe([['slug' => 'Cardiology', 'name' => 'Cardiology'], ['slug' => 'Medicine', 'name' => 'Medicine']])
        ->and($options->languages)->toBe(['bn', 'en'])
        ->and($options->sexes)->toBe(['female']);
});
