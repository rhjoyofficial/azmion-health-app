<?php

declare(strict_types=1);

use App\Modules\Foundation\Backups\MomentOfTheSource;
use App\Modules\Foundation\Backups\NoQuietMoment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\RacePair;

/*
 * The counts a restore is held against belong to one exact place of the log (plan-WP-25 decision 6). Somebody who is in the middle of
 * writing would be missing in the counts and there in the copy, or the other way round, so the moment is taken when nobody is.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
});

afterEach(fn () => $this->pair->down());

function w25q_check(string $connection): void
{
    DB::connection($connection)->table('service_checks')->insert(['service' => 'web', 'checked_at' => '2027-01-15 06:00+00', 'ok' => true]);
}

it('counts every table at a place of the log', function (): void {
    $this->pair->on(fn () => w25q_check(DB::getDefaultConnection()));
    $moment = $this->pair->on(fn (): array => app(MomentOfTheSource::class)->take());

    expect($moment['lsn'])->toMatch('~^[0-9A-F]+/[0-9A-F]+$~')->and($moment['tables'])->toHaveKeys(['persons', 'audit_logs', 'setting_definitions'])
        ->and($moment['tables']['service_checks'])->toBe($this->pair->on(fn (): int => DB::table('service_checks')->count()))
        ->and(array_filter(array_keys($moment['tables']), fn (string $table): bool => str_starts_with($table, 'audit_logs_')))->toBe([]);
});

it('waits for whoever is in the middle of writing, and counts what they wrote', function (): void {
    $before = $this->pair->on(fn (): int => DB::table('service_checks')->count());
    $writer = DB::connection('race_pair_watch');
    $writer->beginTransaction();
    w25q_check('race_pair_watch');
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => $writer->transactionLevel() > 0 ? $writer->commit() : null);

    expect($this->pair->on(fn (): array => app(MomentOfTheSource::class)->take())['tables']['service_checks'])->toBe($before + 1);
    expect($writer->transactionLevel())->toBe(0);
});

it('gives up when somebody never stops, instead of writing down a wrong count', function (): void {
    $writer = DB::connection('race_pair_watch');
    $writer->beginTransaction();
    w25q_check('race_pair_watch');
    Sleep::fake();
    try {
        expect(fn () => $this->pair->on(fn (): array => app(MomentOfTheSource::class)->take()))->toThrow(NoQuietMoment::class);
    } finally {
        $writer->rollBack();
    }
});

it('is never taken inside a transaction, where the view may be an old one', function (): void {
    expect(fn () => $this->pair->committed(fn (): array => app(MomentOfTheSource::class)->take()))->toThrow(LogicException::class);
});
