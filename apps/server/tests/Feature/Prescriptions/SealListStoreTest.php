<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Support\SealListsCheck;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\LockingStore;
use Tests\Support\RxFixtures;

/*
 * Where the nightly lists of seals lie (plan-WP-17 decision 23, package 25h): on a server in a store in which nothing can be changed or taken
 * away before its day. Each list proves it when it is written, and the health page asks the store again. What our settings say counts
 * for nothing.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    RxFixtures::signed(RxFixtures::writing()[0]);
});

/** What the health page would say: null is green. */
function rx25h_health(): ?string
{
    try {
        app(SealListsCheck::class)->run();
    } catch (RuntimeException $red) {
        return $red->getMessage();
    }

    return null;
}

it('does not take a key that may delete nothing for a lock', function (): void {
    $store = LockingStore::install();
    $store->keepsTheDate = false;

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('the list of this night was not written (ListNotLocked)')
        ->and(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(0);
});

it('writes a list that nobody can take away before the audit log that knows it ends', function (): void {
    $store = LockingStore::install();

    expect(Artisan::call('prescriptions:verify'))->toBe(0)->and($store->objects)->toHaveCount(1);
    $list = array_first($store->objects);
    expect(array_key_first($store->objects))->toStartWith('rx-seals/')
        ->and($list['mode'])->toBe('COMPLIANCE')
        ->and(strtotime((string) $list['until']))->toBe($this->clock->now()->addYears(7)->startOfSecond()->getTimestamp())
        ->and(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(1);
    expect(Artisan::call('prescriptions:verify'))->toBe(0, Artisan::output())
        ->and(rx25h_health())->toBeNull();
});

it('takes no list for written that the store would let go', function (): void {
    $store = LockingStore::install();
    $store->letsGo = true;

    expect(Artisan::call('prescriptions:verify'))->toBe(1)
        ->and(Artisan::output())->toContain('the list of this night was not written (ListNotLocked)')
        ->and($store->objects)->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'prescription.seal_list_written')->count())->toBe(0);
});

it('is red on the health page when the store does not lock, whatever our settings say', function (Closure $break, string $says): void {
    $store = LockingStore::install();
    expect(rx25h_health())->toBeNull();
    Artisan::call('prescriptions:verify');
    $break($store);

    expect(rx25h_health())->toBe("seal_lists: {$says}");
})->with([
    'the bucket has no lock' => [fn (LockingStore $store) => $store->saysItLocks = false, 'the store does not lock'],
    'the last list has no date' => [fn (LockingStore $store) => $store->objects = array_map(fn (array $one): array => [...$one, 'mode' => null], $store->objects), 'the last list is not locked'],
    'the last list has a lock that some can open' => [fn (LockingStore $store) => $store->objects = array_map(fn (array $one): array => [...$one, 'mode' => 'GOVERNANCE'], $store->objects), 'the last list is not locked'],
    'the lock of the last list is over' => [fn (LockingStore $store) => $store->objects = array_map(fn (array $one): array => [...$one, 'until' => '2026-12-31T00:00:00Z'], $store->objects), 'the last list is not locked'],
    'the last list is gone' => [fn (LockingStore $store) => $store->objects = [], 'the last list is not locked'],
    'our key may not ask' => [fn (LockingStore $store) => $store->letsUsAsk = false, 'our key may not ask the store about its lock'],
    'nobody answers' => [fn (LockingStore $store) => $store->answers = false, 'the store does not answer'],
]);

it('is red on a real website when the lists lie on a disk without a lock, and says nothing on a PC', function (): void {
    expect(rx25h_health())->toBeNull();
    app()->detectEnvironment(fn (): string => 'production');

    expect(rx25h_health())->toBe('seal_lists: the lists lie where they can be changed');
});

it('names a disk of its own for them, with its own keys', function (): void {
    $disk = config()->array('filesystems.disks.seal_lists');

    expect($disk['driver'])->toBe('s3')->and($disk['object_lock'])->toBeTrue()
        ->and(config('health.checks'))->toContain(SealListsCheck::class);
});
