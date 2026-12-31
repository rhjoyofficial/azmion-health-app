<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Backups\OutsideLog;
use App\Modules\Foundation\Backups\OutsideLogBroken;
use App\Modules\Foundation\Jobs\ShipDeletionLogJob;
use App\Modules\Foundation\Models\DeletionLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * What was deleted is written down outside the database as well, every hour (plan-WP-25 decision 13): after a restore nothing else knows
 * what has to go again. Each file carries the hash of the file before it, so a missing, changed or added one is seen. An hour without a
 * deletion is a file too: otherwise a lost file would look like a quiet hour. The times are those of the database.
 */

beforeEach(function (): void {
    config(['core.backup.outside_disk' => 'outside']);
    $this->disk = Storage::fake('outside');
});

function w25o_line(string $ago, array $more = []): DeletionLog
{
    return DeletionLog::factory()->create(['created_at' => CarbonImmutable::parse((string) DB::scalar("SELECT clock_timestamp() - interval '{$ago}'")), ...$more]);
}

function w25o_ship(int $times = 1): void
{
    for ($one = 0; $one < $times; $one++) {
        app()->call([new ShipDeletionLogJob, 'handle']);
    }
}

function w25o_file(int $number): string
{
    return sprintf('deletion-log/%010d.jsonl', $number);
}

/** @return list<array<string, mixed>> what the outside knows since then */
function w25o_known(string $since = '2020-01-01'): array
{
    return iterator_to_array(app(OutsideLog::class)->since(CarbonImmutable::parse($since)), false);
}

it('writes what was deleted, each file with the hash of the one before', function (): void {
    $person = Person::factory()->create();
    $line = w25o_line('5 minutes', ['person_id' => $person->id, 'rule_key' => 'accounts.deletion', 'method' => 'tombstoned', 'data_type' => 'persons', 'record_id' => $person->id]);
    w25o_ship(2);

    [$first, $second] = DB::table('deletion_shipments')->orderBy('number')->get()->all();
    expect([$first->number, $first->rows, $first->previous_sha256])->toBe([1, 1, null])
        ->and([$second->number, $second->previous_sha256])->toBe([2, $first->sha256])
        ->and($this->disk->files('deletion-log'))->toBe([w25o_file(1), w25o_file(2)])
        ->and($this->disk->get(w25o_file(1)))->toEndWith('{"sha256":"'.$first->sha256.'"}'."\n")
        ->and(w25o_known()[0])->toMatchArray(['id' => $line->id, 'type' => 'persons', 'record' => $person->id, 'person' => $person->id, 'method' => 'tombstoned', 'rule' => 'accounts.deletion']);
});

it('takes along what was committed after the file of its hour had gone', function (): void {
    w25o_ship();
    $late = w25o_line('30 minutes');
    w25o_ship();

    expect(array_column(w25o_known(), 'id'))->toBe([$late->id])->and(DB::table('deletion_shipments')->orderBy('number')->pluck('rows')->all())->toBe([0, 1]);
});

it('writes nothing over a file that lies there with other words, and says so', function (): void {
    w25o_line('5 minutes');
    $this->disk->put(w25o_file(1), 'something else');

    expect(fn () => w25o_ship())->toThrow(OutsideLogBroken::class, 'number 1')
        ->and($this->disk->get(w25o_file(1)))->toBe('something else')->and(DB::table('deletion_shipments')->count())->toBe(0);
});

it('goes on with a file that was written by a run that broke afterwards', function (): void {
    $line = w25o_line('5 minutes');
    w25o_ship();
    $text = $this->disk->get(w25o_file(1));
    DB::statement('ALTER TABLE deletion_shipments DISABLE TRIGGER USER');
    DB::table('deletion_shipments')->delete();
    DB::statement('ALTER TABLE deletion_shipments ENABLE TRIGGER USER');
    w25o_ship();

    expect($this->disk->get(w25o_file(1)))->toBe($text)->and(DB::table('deletion_shipments')->pluck('number')->all())->toBe([1, 2])
        ->and(w25o_known()[0]['id'])->toBe($line->id);
});

it('refuses a file that follows another one than ours', function (): void {
    w25o_ship();
    app(OutsideLog::class)->write(2, CarbonImmutable::now(), str_repeat('a', 64), []);

    expect(fn () => w25o_ship())->toThrow(OutsideLogBroken::class, 'number 2')->and(DB::table('deletion_shipments')->count())->toBe(1);
});

it('refuses to be read when a file is missing or was changed', function (Closure $spoil, string $says): void {
    foreach (range(1, 3) as $number) {
        w25o_line('1 minute');
        w25o_ship();
    }
    $spoil($this->disk);

    expect(fn () => w25o_known())->toThrow(OutsideLogBroken::class, $says);
})->with([
    'one is gone' => [fn ($disk) => $disk->delete(w25o_file(2)), 'number 2'],
    'a line was taken out' => [fn ($disk) => $disk->put(w25o_file(2), strtok((string) $disk->get(w25o_file(2)), "\n")."\n"), 'number 2'],
    'a line was changed' => [fn ($disk) => $disk->put(w25o_file(1), str_replace('"deleted"', '"deletex"', (string) $disk->get(w25o_file(1)))), 'number 1'],
    'the last one is half' => [fn ($disk) => $disk->put(w25o_file(3), substr((string) $disk->get(w25o_file(3)), 0, -20)), 'number 3'],
]);

it('refuses to be read when a whole file was written anew, with a right hash of its own', function (): void {
    foreach (range(1, 3) as $number) {
        w25o_line('1 minute');
        w25o_ship();
    }
    $old = app(OutsideLog::class)->read(1);
    $this->disk->delete(w25o_file(1));
    app(OutsideLog::class)->write(1, $old['until'], $old['previous'], []);

    expect(app(OutsideLog::class)->read(1)['lines'])->toBe([])
        ->and(fn () => w25o_known())->toThrow(OutsideLogBroken::class, 'number 2');
});

it('never writes a number twice, whoever asks', function (): void {
    w25o_line('5 minutes');
    w25o_ship();
    $text = $this->disk->get(w25o_file(1));

    expect(fn () => app(OutsideLog::class)->write(1, CarbonImmutable::now(), null, []))->toThrow(OutsideLogBroken::class, 'number 1')
        ->and($this->disk->get(w25o_file(1)))->toBe($text);
});

it('says until when it knows everything, and gives only what came since the moment asked for', function (): void {
    w25o_line('5 minutes');
    w25o_ship(2);
    $until = CarbonImmutable::parse((string) DB::table('deletion_shipments')->max('until'));

    expect(app(OutsideLog::class)->knowsUntil()?->equalTo($until))->toBeTrue()
        ->and(w25o_known($until->addHours(2)->toIso8601String()))->toBe([]);
    $this->disk->deleteDirectory('deletion-log');
    expect(app(OutsideLog::class)->knowsUntil())->toBeNull();
});

it('keeps the list of what was sent as it is', function (): void {
    w25o_ship();

    schemaRefuses(fn () => DB::table('deletion_shipments')->update(['rows' => 5]), 'append-only table deletion_shipments');
    schemaRefuses(fn () => DB::table('deletion_shipments')->delete(), 'append-only table deletion_shipments');
});
