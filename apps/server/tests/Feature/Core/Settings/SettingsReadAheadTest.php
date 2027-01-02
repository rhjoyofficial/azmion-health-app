<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use App\Core\Settings\WrongSettingType;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SettingsFixtures;

/*
 * Speed package: inside a transaction a setting is read past the shared cache (plan-WP-09 decision 5b), and that cost two statements
 * for each reading. Now it is one, and an Action may name what it will need: readAhead() asks once and remembers it for this
 * transaction only. These tests say when the memory is gone, and that a value from it is the value a plain reading gives.
 * With real commits and a second connection: Schema/Concurrency/SettingsReadAheadCommittedTest.
 */

const READ_AHEAD_KEYS = ['booking.hold_minutes', 'booking.max_unpaid', SettingsFixtures::KEY];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->target = SettingsFixtures::targets();
    $this->settings = app(SettingsService::class);
    // The memory lives in a transaction of the app; the one of the test does not count.
    DB::beginTransaction();
});

/** How many statements about settings $work sends. */
function readAheadAsked(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $asked = array_filter(DB::getQueryLog(), fn (array $one): bool => preg_match('/\bsetting(s|_definitions|_changes)\b/', $one['query']) === 1);
    DB::disableQueryLog();

    return count($asked);
}

it('asks one statement for one reading, and asks again at the next one', function (): void {
    expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1)
        ->and(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1)
        ->and(readAheadAsked(fn () => $this->settings->fresh(SettingsFixtures::KEY)))->toBe(1);
});

it('asks one statement for all keys that are named, and none when they are read', function (): void {
    expect(readAheadAsked(fn () => $this->settings->readAhead(READ_AHEAD_KEYS)))->toBe(1)
        ->and(readAheadAsked(function (): void {
            foreach (READ_AHEAD_KEYS as $key) {
                $this->settings->int($key);
                $this->settings->get($key);
            }
        }))->toBe(0)
        ->and($this->settings->int(SettingsFixtures::KEY))->toBe(15);
});

it('does nothing outside of a transaction, where the shared cache serves', function (): void {
    DB::rollBack();

    expect(readAheadAsked(fn () => $this->settings->readAhead(READ_AHEAD_KEYS)))->toBe(0)
        ->and(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1);
});

it('reads a key that was not named as before', function (): void {
    $this->settings->readAhead(['booking.max_unpaid']);

    expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1);
});

it('gives each reader the value of their own scope, never of a level that was only named with it', function (): void {
    ['doctor' => $doctor, 'speciality' => $speciality, 'area' => $area] = $this->target;
    foreach ([[SettingScope::global(), 20], [SettingScope::speciality($speciality), 30], [SettingScope::doctor($doctor), 40], [SettingScope::area($area), 50]] as [$scope, $value]) {
        $this->settings->set(SettingsFixtures::KEY, $value, $scope, 'Scopes');
    }
    $this->settings->readAhead([SettingsFixtures::KEY], SettingScope::lookup(doctor: $doctor, speciality: $speciality));
    $read = fn (?SettingScope $scope): int => $this->settings->int(SettingsFixtures::KEY, $scope);

    expect(readAheadAsked(fn () => expect([
        $read(null), $read(SettingScope::speciality($speciality)), $read(SettingScope::doctor($doctor)), $read(SettingScope::speciality(strtoupper($speciality))),
        $read(SettingScope::lookup(doctor: $doctor, speciality: $speciality)),
    ])->toBe([20, 30, 40, 30, 40])))->toBe(0)
        // The area was not named: asked, and right.
        ->and(readAheadAsked(fn () => expect($read(SettingScope::area($area)))->toBe(50)))->toBe(1)
        ->and(readAheadAsked(fn () => expect($read(SettingScope::lookup(speciality: $speciality, area: $area)))->toBe(30)))->toBe(1);
});

it('keeps what was named before when more is named, and the scope that was named last for one key', function (): void {
    $speciality = SettingScope::speciality($this->target['speciality']);
    $this->settings->set(SettingsFixtures::KEY, 30, $speciality, 'Scopes');
    $this->settings->readAhead(['booking.max_unpaid', SettingsFixtures::KEY]);
    $this->settings->readAhead([SettingsFixtures::KEY], $speciality);

    expect(readAheadAsked(fn () => expect([$this->settings->int('booking.max_unpaid'), $this->settings->int(SettingsFixtures::KEY, $speciality), $this->settings->int(SettingsFixtures::KEY)])
        ->toBe([(int) $this->settings->fresh('booking.max_unpaid'), 30, 15])))->toBe(1); // the one is fresh()
});

it('lets the clock decide at the reading: a planned value comes into force between the naming and the use', function (): void {
    $this->settings->set(SettingsFixtures::KEY, 77, SettingScope::global(), 'From one o clock', $this->clock->now()->addMinutes(60));
    $this->settings->readAhead([SettingsFixtures::KEY]);
    expect($this->settings->int(SettingsFixtures::KEY))->toBe(15);

    $this->clock->advance('60 minutes');
    expect(readAheadAsked(fn () => expect($this->settings->int(SettingsFixtures::KEY))->toBe(77)))->toBe(0);
});

it('throws at the naming for a key that is not defined, and remembers nothing', function (): void {
    expect(fn () => $this->settings->readAhead([SettingsFixtures::KEY, 'no.such_key']))->toThrow(UnknownSetting::class)
        ->and(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1);
});

it('refuses the wrong type of a named key as before', function (): void {
    $this->settings->readAhead([SettingsFixtures::KEY]);

    expect(fn () => $this->settings->bool(SettingsFixtures::KEY))->toThrow(WrongSettingType::class);
});

it('never answers fresh() from the memory', function (): void {
    $this->settings->readAhead([SettingsFixtures::KEY]);
    DB::table('setting_definitions')->where('key', SettingsFixtures::KEY)->update(['default_value' => '19']); // behind the back of the service

    expect($this->settings->fresh(SettingsFixtures::KEY))->toBe(19)
        ->and($this->settings->int(SettingsFixtures::KEY))->toBe(15);
});

it('forgets at every write of a setting, whichever copy or instance of the service writes', function (Closure $write, int $then): void {
    $scheduled = SettingScope::speciality($this->target['speciality']);
    $this->settings->set(SettingsFixtures::KEY, 25, $scheduled, 'A level to clear');
    $this->settings->set(SettingsFixtures::KEY, 26, SettingScope::global(), 'A change to cancel', $this->clock->now()->addDay());
    $this->settings->readAhead(READ_AHEAD_KEYS, $scheduled);
    expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY, $scheduled)))->toBe(0);

    $write->call($this, $scheduled);

    expect(readAheadAsked(fn () => expect($this->settings->int(SettingsFixtures::KEY, $scheduled))->toBe($then)))->toBe(1)
        // Any setting: also a key that was not written is read again.
        ->and(readAheadAsked(fn () => $this->settings->int('booking.max_unpaid')))->toBe(1);
})->with([
    'set' => [fn (SettingScope $at) => $this->settings->set(SettingsFixtures::KEY, 31, $at, 'New'), 31],
    'set of another key' => [fn (SettingScope $at) => $this->settings->set('booking.max_unpaid', 4, SettingScope::global(), 'New'), 25],
    'clear' => [fn (SettingScope $at) => $this->settings->clear(SettingsFixtures::KEY, $at, 'Gone'), 15],
    'cancel' => [fn (SettingScope $at) => $this->settings->cancel((string) DB::table('setting_changes')->where('key', SettingsFixtures::KEY)->where('new_value', '26')->value('id'), 'No'), 25],
    'the copy that writes as the system' => [fn (SettingScope $at) => $this->settings->asSystem()->set(SettingsFixtures::KEY, 32, $at, 'New'), 32],
    'another instance' => [fn (SettingScope $at) => app()->build(SettingsService::class)->set(SettingsFixtures::KEY, 33, $at, 'New'), 33],
    'definitions seeded again' => [function (SettingScope $at): void {
        DB::table('setting_definitions')->where('key', SettingsFixtures::KEY)->update(['default_value' => '19']);
        app()->build(SettingsService::class)->forget([SettingsFixtures::KEY]);
    }, 25],
]);

it('forgets when the transaction that named it ends', function (bool $commits): void {
    try {
        DB::transaction(function () use ($commits): void {
            $this->settings->readAhead([SettingsFixtures::KEY]);
            expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(0);
            $commits || throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }

    expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1)
        ->and(readAheadAsked(fn () => DB::transaction(fn () => $this->settings->int(SettingsFixtures::KEY))))->toBe(1);
})->with(['commit' => true, 'rollback' => false]);

it('keeps it through a transaction inside that commits, and forgets it when one inside is rolled back', function (): void {
    DB::transaction(function (): void {
        $this->settings->readAhead([SettingsFixtures::KEY]);
        DB::transaction(fn () => expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(0));
        expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(0);

        DB::beginTransaction();
        DB::rollBack();
        expect(readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY)))->toBe(1);
    });
});

it('begins empty when a transaction runs again after a deadlock, also where Laravel says nothing about the rollback', function (): void {
    $asked = [];
    $attempt = 0;
    try {
        // Inside a transaction a deadlock ends the inner one without the event of a rollback (ManagesTransactions::handleTransactionException).
        DB::transaction(function () use (&$asked, &$attempt): void {
            $attempt++;
            $asked[] = readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY));
            $this->settings->readAhead([SettingsFixtures::KEY]);
            throw new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
        }, 3);
    } catch (DeadlockException) {
    }
    DB::transaction(function () use (&$asked): void {
        $asked[] = readAheadAsked(fn () => $this->settings->int(SettingsFixtures::KEY));
    });

    expect($attempt)->toBe(1)->and($asked)->toBe([1, 1]);
});

it('is seen by a job that runs at once inside the transaction, which reads the same moment', function (): void {
    $asked = DB::transaction(function (): int {
        $this->settings->readAhead([SettingsFixtures::KEY]);

        return readAheadAsked(fn () => dispatch_sync(function (): void {
            expect(app()->build(SettingsService::class)->int(SettingsFixtures::KEY))->toBe(15);
        }));
    });

    expect($asked)->toBe(0);
});
