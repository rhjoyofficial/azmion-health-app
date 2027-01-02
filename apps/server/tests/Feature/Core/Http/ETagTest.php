<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * ETag, the row version (shared base of WP-08 and WP-09, piece 6; plan-WP-09 decision 53, plan-WP-08 decision 8):
 * a weak hash of the row id and updated_at in MICROSECONDS, made and compared in SQL, so the time never passes
 * through Carbon and the query builder (they drop the microseconds, CLAUDE.md). check() locks the row with a no-op
 * UPDATE and compares in that statement; touch() makes the version new after a save. The two-connection proof is
 * tests/Feature/Schema/Concurrency/StaleWriteRaceTest.php.
 *
 * The rows are areas (a uuid key and updated_at, like every record): a country needs no parent.
 */

beforeEach(function (): void {
    // Asked as an Action asks: inside the transaction that saves. The one of the test does not count.
    DB::beginTransaction();
});

function etagRow(string $updatedAt = '2027-01-15 06:00:00.123456+00'): string
{
    $id = (string) Str::uuid7();
    // The time goes in with the INSERT (as text, so it keeps its microseconds). It used to be set by an UPDATE
    // after the insert, which only gives this time while it is later than the day the test runs.
    DB::table('areas')->insert([
        'id' => $id, 'level' => 'country', 'code' => 'T-'.Str::upper(Str::random(10)), 'name_en' => 'Test', 'name_bn' => 'পরীক্ষা', 'sort' => 1,
        'updated_at' => $updatedAt,
    ]);

    return $id;
}

function etagStoredTime(string $id): string
{
    return (string) DB::scalar("SELECT to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM areas WHERE id = ?", [$id]);
}

it('is a weak validator over the table, the row id and updated_at in microseconds', function (): void {
    $id = etagRow('2027-01-15 06:00:00.123456+00');
    // 2027-01-15 06:00:00.123456 UTC as microseconds since 1970.
    $micros = '1799992800123456';

    expect(ETag::of('areas', $id))->toBe('W/"'.substr(hash('sha256', "areas:{$id}:{$micros}"), 0, 32).'"')
        ->and(ETag::of('areas', $id))->toBe(ETag::of('areas', $id));
});

it('changes when updated_at moves by one microsecond, inside the same second', function (): void {
    $id = etagRow('2027-01-15 06:00:00.000001+00');
    $first = ETag::of('areas', $id);

    DB::statement("UPDATE areas SET updated_at = '2027-01-15 06:00:00.000002+00' WHERE id = ?", [$id]);

    expect(ETag::of('areas', $id))->not->toBe($first);
});

it('differs from row to row, and has no version for a row that is not there', function (): void {
    $one = etagRow();
    $two = etagRow();

    expect(ETag::of('areas', $one))->not->toBe(ETag::of('areas', $two))
        ->and(ETag::of('areas', (string) Str::uuid7()))->toBeNull()
        ->and(ETag::of('areas', 'not-a-uuid'))->toBeNull();
});

it('lets a save through when the version sent is the row\'s version, however the client wrote it', function (): void {
    $id = etagRow();
    $version = (string) ETag::of('areas', $id);
    $bare = substr($version, 3, -1);

    expect(ETag::check('areas', $id, $version))->toBe($version)
        ->and(ETag::check('areas', $id, '"'.$bare.'"'))->toBe($version)
        ->and(ETag::check('areas', $id, $bare))->toBe($version)
        // The no-op UPDATE of the check changes nothing a reader can see.
        ->and(etagStoredTime($id))->toBe('2027-01-15 06:00:00.123456');
});

it('refuses a save whose version is old, empty, a wildcard or not a version', function (string $sent): void {
    $id = etagRow('2027-01-15 06:00:00.000001+00');
    $old = (string) ETag::of('areas', $id);
    DB::statement("UPDATE areas SET updated_at = '2027-01-15 06:00:00.000002+00' WHERE id = ?", [$id]);

    expect(fn () => ETag::check('areas', $id, $sent === 'old' ? $old : $sent))->toThrow(StaleWrite::class);
})->with(['old', '', '*', 'W/"*"', 'version-7', 'W/"00000000000000000000000000000000"']);

it('refuses a save that sent no version at all', function (): void {
    $id = etagRow();

    expect(fn () => ETag::check('areas', $id, null))->toThrow(StaleWrite::class);
});

it('refuses a save of a row that is gone', function (): void {
    $id = etagRow();
    $version = (string) ETag::of('areas', $id);
    DB::table('areas')->where('id', $id)->delete();

    expect(fn () => ETag::check('areas', $id, $version))->toThrow(StaleWrite::class)
        ->and(fn () => ETag::check('areas', 'not-a-uuid', $version))->toThrow(StaleWrite::class)
        ->and(fn () => ETag::touch('areas', $id))->toThrow(StaleWrite::class);
});

it('checks only inside the transaction that saves', function (): void {
    $id = etagRow();
    $version = (string) ETag::of('areas', $id);
    config(['database.connections.etag_plain' => config('database.connections.'.config('database.default'))]);

    try {
        // A connection with no open transaction: the lock would be gone before the save.
        expect(fn () => ETag::check('areas', $id, $version, 'etag_plain'))->toThrow(LogicException::class)
            ->and(fn () => ETag::touch('areas', $id, 'etag_plain'))->toThrow(LogicException::class);
    } finally {
        DB::purge('etag_plain');
    }
});

it('makes the version new on touch, and says the new one', function (): void {
    TestClock::install('2027-01-15 06:00:01');
    $id = etagRow('2027-01-15 06:00:00.123456+00');
    $before = (string) ETag::of('areas', $id);

    $after = ETag::touch('areas', $id);

    expect($after)->toMatch('/^W\/"[0-9a-f]{32}"$/')
        ->and($after)->not->toBe($before)
        ->and($after)->toBe(ETag::of('areas', $id))
        // The time is the Clock's, with its microseconds.
        ->and(etagStoredTime($id))->toBe('2027-01-15 06:00:01.000000');
});

it('moves the version forward on touch even when the clock stands still or is behind the row', function (): void {
    // A frozen clock (a test) or a clock set back (a server): the row's time still moves, one microsecond at least.
    TestClock::install('2027-01-15 06:00:00');
    $id = etagRow('2027-01-15 06:00:00.999999+00');

    $first = ETag::touch('areas', $id);
    $second = ETag::touch('areas', $id);

    expect($first)->not->toBe($second)
        ->and(etagStoredTime($id))->toBe('2027-01-15 06:00:01.000001');
});

it('refuses the second of two saves made from the same page inside one second', function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $id = etagRow('2027-01-15 05:00:00+00');
    $page = (string) ETag::of('areas', $id);
    $save = function (string $version, string $name) use ($id): string {
        return DB::transaction(function () use ($id, $version, $name): string {
            ETag::check('areas', $id, $version);
            DB::table('areas')->where('id', $id)->update(['name_en' => $name]);

            return ETag::touch('areas', $id);
        });
    };

    $new = $save($page, 'First save');

    expect(fn () => $save($page, 'Second save'))->toThrow(StaleWrite::class)
        ->and(DB::table('areas')->where('id', $id)->value('name_en'))->toBe('First save')
        // The page that reloaded has the new version and may save.
        ->and($save($new, 'Third save'))->not->toBe($new)
        ->and(DB::table('areas')->where('id', $id)->value('name_en'))->toBe('Third save');
});

it('gives a model its row version', function (): void {
    $id = etagRow();
    $model = User::factory()->create();

    expect(ETag::forModel($model))->toBe(ETag::of('users', $model->id))
        ->and(ETag::forModel($model))->not->toBe(ETag::of('areas', $id))
        ->and(fn () => ETag::forModel(new User))->toThrow(LogicException::class);
});

it('reads a record whose key is not called id (staff_profiles.user_id)', function (): void {
    DB::statement('CREATE TEMPORARY TABLE etag_keyed (user_id uuid PRIMARY KEY, updated_at timestamptz(6) NOT NULL) ON COMMIT DROP');
    $id = (string) Str::uuid7();
    DB::statement("INSERT INTO etag_keyed VALUES (?, '2027-01-15 06:00:00.123456+00')", [$id]);
    TestClock::install('2027-01-15 07:00:00');

    $version = ETag::of('etag_keyed', $id, key: 'user_id');

    expect($version)->toBe('W/"'.substr(hash('sha256', "etag_keyed:{$id}:1799992800123456"), 0, 32).'"')
        ->and(ETag::check('etag_keyed', $id, $version, key: 'user_id'))->toBe($version)
        ->and(ETag::touch('etag_keyed', $id, key: 'user_id'))->not->toBe($version)
        ->and(fn () => ETag::check('etag_keyed', $id, $version, key: 'user_id'))->toThrow(StaleWrite::class);
});

it('takes only a plain table name and a plain key name', function (string $table): void {
    expect(fn () => ETag::of($table, (string) Str::uuid7()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ETag::of('areas', (string) Str::uuid7(), key: $table))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ETag::check($table, (string) Str::uuid7(), 'W/"x"'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ETag::touch($table, (string) Str::uuid7()))->toThrow(InvalidArgumentException::class);
})->with(['areas; DROP TABLE areas', 'areas"', 'public.areas', '', 'Areas', 'id = id OR 1']);
