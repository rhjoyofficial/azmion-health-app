<?php

declare(strict_types=1);

use App\Core\CoreServiceProvider;
use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;
use Tests\Support\ArrayDoctorDirectory;
use Tests\Support\DoctorDirectoryContract;

/*
 * Shared base of WP-10 and WP-11 (plan-WP-10 decision 27 and "Shared base" item 2): the public read of doctors is the
 * empty default until a module binds its adapter. A build without the adapter shows no doctor at all. The Doctors module
 * binds one now (DoctorDirectoryBoundTest), so its binding is taken away here first.
 */
beforeEach(function (): void {
    app()->offsetUnset(PublicDoctorDirectory::class);
    (new CoreServiceProvider(app()))->register();
});

// Every rule of the contract that holds with no doctor holds for the default too.
DoctorDirectoryContract::runWithoutDoctors('the empty default', fn (): PublicDoctorDirectory => app(PublicDoctorDirectory::class));

it('is what the container gives for the contract when no module has bound an adapter', function (): void {
    expect(app()->bound(PublicDoctorDirectory::class))->toBeTrue()
        ->and(app(PublicDoctorDirectory::class))->toBeInstanceOf(EmptyDoctorDirectory::class);
});

it('gives the empty answer of each method, in both languages, whatever is asked, and runs no query', function (string $locale): void {
    $directory = app(PublicDoctorDirectory::class);
    $everyFilter = new DoctorFilters(q: 'Rahim', speciality: 'cardiology', language: 'bn', sex: 'female', feeMinTaka: 100, feeMaxTaka: 900,
        availableFrom: DoctorDirectoryContract::at('+2 days'));

    DB::flushQueryLog();
    DB::enableQueryLog();

    foreach ([new DoctorFilters, $everyFilter] as $filters) {
        foreach ([null, 'any-cursor'] as $cursor) {
            $page = $directory->list($filters, $locale, $cursor, 12);

            expect($page)->toBeInstanceOf(DoctorPage::class)
                ->and($page->items)->toBe([])
                ->and($page->nextCursor)->toBeNull()
                ->and($page->prevCursor)->toBeNull();
        }
    }

    $options = $directory->options($locale);
    $ids = [];
    foreach ($directory->publicIds() as $id) {
        $ids[] = $id;
    }

    expect($directory->find('0195b3c6-7f00-7000-8000-00000000beef', $locale))->toBeNull()
        ->and($options)->toBeInstanceOf(DirectoryOptions::class)
        ->and($options->specialities)->toBe([])
        ->and($options->languages)->toBe([])
        ->and($options->sexes)->toBe([])
        ->and($ids)->toBe([])
        ->and(DB::getQueryLog())->toBe([], 'the empty default must not touch the database');

    DB::disableQueryLog();
})->with(['bn', 'en']);

it('lets a later bind win: the adapter of a module replaces the default', function (): void {
    $adapter = new ArrayDoctorDirectory(app(Clock::class));

    app()->bind(PublicDoctorDirectory::class, fn (): PublicDoctorDirectory => $adapter);

    expect(app(PublicDoctorDirectory::class))->toBe($adapter);
});

it('keeps a binding that was made before Core registers: the default is bound only when nothing else is (bindIf)', function (): void {
    $adapter = new ArrayDoctorDirectory(app(Clock::class));
    app()->bind(PublicDoctorDirectory::class, fn (): PublicDoctorDirectory => $adapter);

    // The same register() the framework runs at boot, now with an adapter already in the container.
    (new CoreServiceProvider(app()))->register();

    expect(app(PublicDoctorDirectory::class))->toBe($adapter);
});

it('holds no state and needs nothing to be built: the default cannot fail to resolve', function (): void {
    $class = new ReflectionClass(EmptyDoctorDirectory::class);

    expect($class->isFinal())->toBeTrue()
        ->and($class->getConstructor())->toBeNull()
        ->and($class->getProperties())->toBe([])
        ->and($class->implementsInterface(PublicDoctorDirectory::class))->toBeTrue();
});
