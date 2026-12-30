<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * A race test opens connections of its own and often keeps the PDO on the test ($this->a, $this->pdo). Laravel closes its
 * connections after every test, but a PDO that somebody still holds stays open until PHP collects its garbage. In a long
 * run that is seldom enough for hundreds of them, and then PostgreSQL refuses everybody: "sorry, too many clients already".
 *
 * So the base of the tests lets go of them itself. The collector is off here, or it could hide the fault by chance.
 * The tests go in pairs: the first one leaves a connection behind, the next one looks for it.
 */

beforeAll(fn () => gc_disable());

afterAll(fn () => gc_enable());

/** A connection of its own to the database of this test, with a name PostgreSQL shows. */
function leftBehindPdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    $pdo = DB::connection($name)->getPdo();
    $pdo->exec("SET application_name = '{$name}'");

    return $pdo;
}

/** How many connections of this name are open. PostgreSQL needs a moment to end one, so a number above none is asked again. */
function leftBehindOpen(string $name, float $seconds = 3.0): int
{
    $until = microtime(true) + $seconds;
    do {
        DB::select('SELECT pg_stat_clear_snapshot()');
        $open = (int) DB::scalar('SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND application_name = ?', [$name]);
        if ($open === 0) {
            return 0;
        }
        usleep(50_000);
    } while (microtime(true) < $until);

    return $open;
}

it('opens a connection and keeps its PDO on the test', function (): void {
    $this->a = leftBehindPdo('left_behind_pdo');

    expect(leftBehindOpen('left_behind_pdo', 0))->toBe(1);
});

it('finds no connection of a PDO the test before kept', function (): void {
    expect(leftBehindOpen('left_behind_pdo'))->toBe(0);
})->depends('it opens a connection and keeps its PDO on the test');

it('opens two connections and keeps them in a list on the test', function (): void {
    $this->both = ['first' => leftBehindPdo('left_behind_list'), 'more' => [leftBehindPdo('left_behind_list_deep')]];

    expect(leftBehindOpen('left_behind_list', 0))->toBe(1)->and(leftBehindOpen('left_behind_list_deep', 0))->toBe(1);
});

it('finds no connection of a list the test before kept', function (): void {
    expect(leftBehindOpen('left_behind_list'))->toBe(0)->and(leftBehindOpen('left_behind_list_deep'))->toBe(0);
})->depends('it opens two connections and keeps them in a list on the test');
