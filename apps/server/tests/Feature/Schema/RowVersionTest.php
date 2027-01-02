<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Modules\Admin\Models\Area;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Architecture\Support\SourceScan;

/*
 * A writer cannot forget the row version (shared base of WP-08 and WP-09, piece 6; independent verification,
 * finding C-1).
 *
 * The version behind App\Core\Http\ETag is the row's updated_at. Before this, only ETag::touch() moved it: a
 * query-builder write that left updated_at alone, or set it from Carbon (whole seconds), kept the old version, and a
 * save from an older page then wrote over that change. Now the database moves it: a table whose rows carry a
 * version gets the trigger `zz_row_version` (RowVersion::guard() in its migration), which puts updated_at at least
 * one microsecond past the old value on every UPDATE that changes the row and did not move it forward itself.
 *
 * Three parts:
 * 1. the trigger on `areas` (the table the base guards itself);
 * 2. the helper, on a scratch table: the whole row, a list of columns (for a table that is written often for
 *    other reasons), what it refuses;
 * 3. the rule that fails the gate: every table named in an ETag::check(), ETag::touch() or ETag::of() call in
 *    app/ carries the trigger, and no such call hides its table. Proven on a planted fixture.
 *
 * The same with real commits at READ COMMITTED and REPEATABLE READ: Concurrency/StaleWriteRaceTest.php.
 */

/** An areas row whose updated_at is a known time in the past, with microseconds. */
function rowVersionArea(string $updatedAt = '2026-11-01 10:00:00.250000+00'): string
{
    $id = (string) Str::uuid7();
    DB::insert(
        "INSERT INTO areas (id, level, code, name_en, name_bn, sort, updated_at) VALUES (?, 'country', ?, 'As the page showed it', 'পরীক্ষা', 1, ?::timestamptz)",
        [$id, 'T-RV-'.Str::upper(Str::random(10)), $updatedAt],
    );

    return $id;
}

/** updated_at of a row as microseconds since 1970 (a number that only ever grows on a guarded table). */
function rowVersionMicros(string $table, string $id): int
{
    return (int) DB::scalar("SELECT (extract(epoch FROM updated_at) * 1000000)::bigint FROM {$table} WHERE id = ?", [$id]);
}

/** A scratch table with a json column, gone with the test's transaction. Returns the id of its one row. */
function rowVersionScratch(): string
{
    DB::statement(<<<'SQL'
        CREATE TABLE row_version_scratch (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            name text,
            seen_at timestamptz,
            notes json,
            updated_at timestamptz(6) NOT NULL DEFAULT now()
        )
        SQL);

    return (string) DB::scalar("INSERT INTO row_version_scratch (name, notes, updated_at) VALUES ('first', '{\"k\": 1}', '2026-11-01 10:00:00.250000+00') RETURNING id");
}

/**
 * What the rule has against these calls: a call whose table is not in the source, a table without the trigger, a
 * trigger that is switched off, a trigger another BEFORE UPDATE trigger fires after (that one could still change
 * the row). Empty when all is well.
 *
 * @param  list<array{call: string, table: string|null}>  $calls
 * @return list<string>
 */
function rowVersionProblems(array $calls): array
{
    $problems = [];
    $tables = [];
    foreach ($calls as $call) {
        if ($call['table'] === null) {
            $problems[] = "{$call['call']} does not name its table as a plain string";
        } else {
            $tables[$call['table']] = true;
        }
    }
    foreach (array_keys($tables) as $table) {
        $trigger = DB::selectOne(<<<'SQL'
            SELECT t.tgenabled::text AS enabled,
                   (SELECT count(*) FROM pg_trigger o
                     WHERE o.tgrelid = t.tgrelid AND NOT o.tgisinternal AND (o.tgtype & 19) = 19 AND o.tgname > t.tgname) AS later
              FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
             WHERE t.tgrelid = to_regclass('public.' || quote_ident(?::text)) AND p.proname = 'core_row_version'
               AND NOT t.tgisinternal AND (t.tgtype & 19) = 19
            SQL, [$table]);
        if ($trigger === null) {
            $problems[] = "{$table} has no row version trigger: call RowVersion::guard('{$table}') in a migration";
        } elseif (! in_array($trigger->enabled, ['O', 'A'], true)) {
            $problems[] = "{$table}: the row version trigger is switched off";
        } elseif ((int) $trigger->later > 0) {
            $problems[] = "{$table}: another BEFORE UPDATE trigger fires after the row version trigger";
        }
    }
    sort($problems);

    return $problems;
}

describe('the row version trigger on areas', function (): void {
    it('moves the version when a writer changes the row and never calls touch()', function (): void {
        $id = rowVersionArea();
        $page = (string) ETag::of('areas', $id);
        $before = rowVersionMicros('areas', $id);

        DB::table('areas')->where('id', $id)->update(['name_en' => 'Changed by a writer without touch']);

        expect(ETag::of('areas', $id))->not->toBe($page)
            ->and(rowVersionMicros('areas', $id))->toBeGreaterThan($before)
            // So the save from the older page is refused.
            ->and(fn () => DB::transaction(fn () => ETag::check('areas', $id, $page)))->toThrow(StaleWrite::class);
    });

    it('moves the version on each of two writes that set updated_at from Carbon inside one second', function (): void {
        $id = rowVersionArea();
        // The query builder writes a Carbon time without its microseconds (CLAUDE.md): both store the same second.
        $time = CarbonImmutable::parse('2031-05-01 08:00:00.100000 UTC');

        DB::table('areas')->where('id', $id)->update(['name_en' => 'Builder 1', 'updated_at' => $time]);
        $one = ETag::of('areas', $id);
        DB::table('areas')->where('id', $id)->update(['name_en' => 'Builder 2', 'updated_at' => $time->addMicroseconds(700_000)]);

        expect(ETag::of('areas', $id))->not->toBe($one);
    });

    it('moves the version on each of two Eloquent saves inside one second', function (): void {
        TestClock::install('2031-05-01 08:00:00');
        $area = Area::query()->findOrFail(rowVersionArea());

        $area->name_en = 'Saved once';
        $area->save();
        $one = ETag::forModel($area);
        $area->name_en = 'Saved twice';
        $area->save();

        expect(ETag::forModel($area))->not->toBe($one);
    });

    it('never gives a row an earlier version again, whatever a writer puts into updated_at', function (): void {
        $id = rowVersionArea('2026-11-01 10:00:00.250000+00');
        $first = (string) ETag::of('areas', $id);
        $start = rowVersionMicros('areas', $id);

        // Set back, then set to exactly the time the first version was made of.
        DB::statement("UPDATE areas SET name_en = 'Set back', updated_at = '2020-01-01 00:00:00+00' WHERE id = ?", [$id]);
        $afterSetBack = rowVersionMicros('areas', $id);
        DB::statement("UPDATE areas SET name_en = 'Set to the old time', updated_at = '2026-11-01 10:00:00.250000+00' WHERE id = ?", [$id]);

        expect($afterSetBack)->toBeGreaterThan($start)
            ->and(rowVersionMicros('areas', $id))->toBeGreaterThan($afterSetBack)
            ->and(ETag::of('areas', $id))->not->toBe($first);
    });

    it('leaves the version alone when an UPDATE changes nothing: the lock of check() and of a set version', function (): void {
        $id = rowVersionArea();
        $page = (string) ETag::of('areas', $id);

        // The lock ETag::check() takes; the lock WP-08 and WP-09 take before they compute a set version; a save
        // that writes the values the row already has.
        DB::statement('UPDATE areas SET updated_at = updated_at WHERE id = ?', [$id]);
        DB::statement('UPDATE areas SET id = id WHERE id = ?', [$id]);
        DB::table('areas')->where('id', $id)->update(['name_en' => 'As the page showed it', 'sort' => 1]);

        expect(ETag::of('areas', $id))->toBe($page)
            ->and(DB::transaction(fn () => ETag::check('areas', $id, $page)))->toBe($page)
            ->and(ETag::of('areas', $id))->toBe($page);
    });

    it('leaves a time alone that the statement itself moved forward: touch() still writes the time of the Clock', function (): void {
        TestClock::install('2031-05-01 08:00:00');
        $id = rowVersionArea();

        DB::table('areas')->where('id', $id)->update(['name_en' => 'Saved']);
        DB::transaction(fn () => ETag::touch('areas', $id));

        expect(DB::scalar("SELECT to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM areas WHERE id = ?", [$id]))
            ->toBe('2031-05-01 08:00:00.000000');
    });
});

describe('RowVersion, the helper a migration calls', function (): void {
    it('guards the whole row: any change moves the version, a json column included, and no change does not', function (): void {
        $id = rowVersionScratch();
        RowVersion::guard('row_version_scratch');
        $versions = [(string) ETag::of('row_version_scratch', $id)];

        DB::statement('UPDATE row_version_scratch SET name = ? WHERE id = ?', ['second', $id]);
        $versions[] = (string) ETag::of('row_version_scratch', $id);
        DB::statement('UPDATE row_version_scratch SET notes = ? WHERE id = ?', ['{"k": 2}', $id]);
        $versions[] = (string) ETag::of('row_version_scratch', $id);
        DB::statement('UPDATE row_version_scratch SET seen_at = ? WHERE id = ?', ['2026-12-01 00:00:00+00', $id]);
        $versions[] = (string) ETag::of('row_version_scratch', $id);

        // The same values again, and the no-op lock: nothing moves.
        DB::statement('UPDATE row_version_scratch SET name = ?, notes = ?, updated_at = updated_at WHERE id = ?', ['second', '{"k": 2}', $id]);

        expect(array_unique($versions))->toHaveCount(4)
            ->and(ETag::of('row_version_scratch', $id))->toBe($versions[3])
            ->and(RowVersion::guards('row_version_scratch'))->toBeTrue();
    });

    it('guards only the named columns of a table that is written often for other reasons', function (): void {
        $id = rowVersionScratch();
        RowVersion::guard('row_version_scratch', ['name', 'notes']);
        $page = (string) ETag::of('row_version_scratch', $id);

        // The frequent write (a sign-in stamps seen_at) leaves an open form fresh.
        DB::statement('UPDATE row_version_scratch SET seen_at = ? WHERE id = ?', ['2026-12-01 00:00:00+00', $id]);
        $afterOther = (string) ETag::of('row_version_scratch', $id);

        DB::statement('UPDATE row_version_scratch SET name = ? WHERE id = ?', ['second', $id]);
        $afterName = (string) ETag::of('row_version_scratch', $id);
        DB::statement('UPDATE row_version_scratch SET notes = ? WHERE id = ?', ['{"k": 2}', $id]);
        $afterNotes = (string) ETag::of('row_version_scratch', $id);
        DB::statement('UPDATE row_version_scratch SET name = NULL WHERE id = ?', [$id]);
        $afterNull = (string) ETag::of('row_version_scratch', $id);
        DB::statement('UPDATE row_version_scratch SET name = NULL, notes = ? WHERE id = ?', ['{"k": 2}', $id]);

        expect($afterOther)->toBe($page)
            ->and(array_unique([$page, $afterName, $afterNotes, $afterNull]))->toHaveCount(4)
            ->and(ETag::of('row_version_scratch', $id))->toBe($afterNull)
            ->and(RowVersion::guards('row_version_scratch'))->toBeTrue();
    });

    it('can be called again (the newer call wins) and taken off', function (): void {
        $id = rowVersionScratch();
        RowVersion::guard('row_version_scratch', ['name']);
        RowVersion::guard('row_version_scratch');
        $page = (string) ETag::of('row_version_scratch', $id);

        DB::statement('UPDATE row_version_scratch SET seen_at = ? WHERE id = ?', ['2026-12-01 00:00:00+00', $id]);
        $guarded = (string) ETag::of('row_version_scratch', $id);

        RowVersion::unguard('row_version_scratch');
        DB::statement('UPDATE row_version_scratch SET name = ? WHERE id = ?', ['second', $id]);

        expect($guarded)->not->toBe($page)
            ->and(ETag::of('row_version_scratch', $id))->toBe($guarded)
            ->and(RowVersion::guards('row_version_scratch'))->toBeFalse()
            ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'row_version_scratch'::regclass AND NOT tgisinternal"))->toBe(0);
    });

    it('refuses what it cannot guard', function (Closure $guard): void {
        rowVersionScratch();
        DB::statement('CREATE TABLE row_version_untimed (id uuid PRIMARY KEY, name text)');

        expect($guard)->toThrow(InvalidArgumentException::class)
            ->and(RowVersion::guards('row_version_scratch'))->toBeFalse()
            ->and(RowVersion::guards('row_version_untimed'))->toBeFalse();
    })->with([
        'a name that is not a plain word' => [fn () => RowVersion::guard('row_version_scratch; DROP TABLE areas')],
        'a column that is not a plain word' => [fn () => RowVersion::guard('row_version_scratch', ['name) OR (true'])],
        'a column the table does not have' => [fn () => RowVersion::guard('row_version_scratch', ['nmae'])],
        'a table without updated_at' => [fn () => RowVersion::guard('row_version_untimed')],
        'a table that is not there' => [fn () => RowVersion::guard('row_version_nowhere')],
    ]);
});

describe('the rule that fails the gate', function (): void {
    it('reads every planted ETag call with its table, and marks every call that hides its table', function (): void {
        $fixture = dirname(__DIR__, 2).'/Fixtures/Architecture/RowVersionCalls.php';
        $planted = [];
        foreach (file($fixture) ?: [] as $index => $line) {
            if (preg_match('~// (?:TABLE: (\w+)|BAD)~', $line, $match) === 1) {
                $planted[$index + 1] = $match[1] ?? null;
            }
        }

        $reported = [];
        foreach (SourceScan::rowVersionCalls([$fixture]) as $call) {
            $reported[(int) (preg_match('/:(\d+) /', $call['call'], $match) === 1 ? $match[1] : 0)] = $call['table'];
        }

        expect(array_filter($planted, fn (?string $table): bool => $table === null))->toHaveCount(8)
            ->and(array_filter($planted, fn (?string $table): bool => $table !== null))->toHaveCount(8)
            ->and($reported)->toBe($planted);
    });

    it('has something against a table without the trigger, a trigger switched off or outrun, and a hidden table', function (): void {
        rowVersionScratch();
        $call = fn (?string $table): array => ['call' => 'app/Planted.php:1 ETag::check()', 'table' => $table];
        $problems = [];

        $problems['no trigger'] = rowVersionProblems([$call('row_version_scratch')]);
        RowVersion::guard('row_version_scratch');
        $problems['guarded'] = rowVersionProblems([$call('row_version_scratch'), $call('row_version_scratch')]);
        DB::statement('ALTER TABLE row_version_scratch DISABLE TRIGGER zz_row_version');
        $problems['switched off'] = rowVersionProblems([$call('row_version_scratch')]);
        DB::statement('ALTER TABLE row_version_scratch ENABLE TRIGGER zz_row_version');
        DB::statement('CREATE TRIGGER zzz_after_it BEFORE UPDATE ON row_version_scratch FOR EACH ROW EXECUTE FUNCTION core_areas_guard()');
        $problems['outrun'] = rowVersionProblems([$call('row_version_scratch')]);
        $problems['hidden'] = rowVersionProblems([$call(null)]);
        $problems['not a table'] = rowVersionProblems([$call('row_version_nowhere')]);

        expect($problems)->toBe([
            'no trigger' => ["row_version_scratch has no row version trigger: call RowVersion::guard('row_version_scratch') in a migration"],
            'guarded' => [],
            'switched off' => ['row_version_scratch: the row version trigger is switched off'],
            'outrun' => ['row_version_scratch: another BEFORE UPDATE trigger fires after the row version trigger'],
            'hidden' => ['app/Planted.php:1 ETag::check() does not name its table as a plain string'],
            'not a table' => ["row_version_nowhere has no row version trigger: call RowVersion::guard('row_version_nowhere') in a migration"],
        ]);
    });

    it('finds the trigger on areas, the table the base guards', function (): void {
        expect(rowVersionProblems([['call' => 'the base', 'table' => 'areas']]))->toBe([]);
    });

    it('holds for app/: every table a row version is used on carries the trigger, and no call hides its table', function (): void {
        expect(rowVersionProblems(SourceScan::rowVersionCalls(SourceScan::appFiles())))->toBe([]);
    });
});
