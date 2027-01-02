<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;

uses(RefreshDatabase::class);

/** The state of the scan in a row of `files` (migration 025060). @param array<string, mixed> $with */
function scanRow(array $with = []): string
{
    $id = (string) Str::uuid7();
    DB::table('files')->insert([
        'id' => $id, 'bucket' => 'vault', 'object_key' => "scan/{$id}", 'mime' => 'application/pdf', 'size_bytes' => 1,
        'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'encryption' => 'envelope', 'wrapped_data_key' => 'k', ...$with,
    ]);

    return $id;
}

const SCAN_CLEAN = ['scan_state' => 'clean', 'scan_next_at' => null, 'scanned_at' => '2027-01-02 10:00:00+00', 'scan_signatures' => '1.5.5/1', 'scan_signatures_at' => '2027-01-02 08:00:00+00'];
const SCAN_REFUSED = ['scan_state' => 'refused', 'scan_found' => 'Eicar-Signature'] + SCAN_CLEAN;
const SCAN_UNCHECKED = ['scan_state' => 'unchecked', 'scan_found' => 'Heuristics.Limits.Exceeded.MaxFiles'] + SCAN_CLEAN;
const SCAN_OURS = ['scan_state' => 'not_needed', 'scan_next_at' => null];

it('lets a row that says nothing wait, so nothing is handed out by mistake', function (): void {
    $row = DB::table('files')->find(scanRow());

    expect($row->scan_state)->toBe('waiting')->and($row->scan_next_at)->not->toBeNull()->and($row->scan_tries)->toBe(0);
});

it('takes the five states as they are meant', function (array $row): void {
    expect(DB::table('files')->find(scanRow($row))->scan_state)->toBe($row['scan_state']);
})->with([[SCAN_CLEAN], [SCAN_REFUSED], [SCAN_UNCHECKED], [SCAN_OURS]]);

it('refuses a row that contradicts itself', function (array $row, string $rule): void {
    expect(fn () => scanRow($row))->toThrow(QueryException::class, $rule);
})->with([
    'a word nobody knows' => [['scan_state' => 'perhaps', 'scan_next_at' => null], 'files_scan_state_check'],
    'waits for nothing' => [['scan_next_at' => null], 'files_scan_waits_check'],
    'clean and still waiting' => [['scan_next_at' => '2027-01-02 10:00:00+00'] + SCAN_CLEAN, 'files_scan_waits_check'],
    'clean, nobody knows when' => [['scanned_at' => null] + SCAN_CLEAN, 'files_scan_verdict_check'],
    'clean, nobody knows by what' => [['scan_signatures' => null] + SCAN_CLEAN, 'files_scan_verdict_check'],
    'clean, by signatures of no date' => [['scan_signatures_at' => null] + SCAN_CLEAN, 'files_scan_verdict_check'],
    'could not be checked, nobody knows why' => [['scan_found' => null] + SCAN_UNCHECKED, 'files_scan_found_check'],
    'could not be checked, nobody knows when' => [['scanned_at' => null] + SCAN_UNCHECKED, 'files_scan_verdict_check'],
    'refused for no reason' => [['scan_found' => null] + SCAN_REFUSED, 'files_scan_found_check'],
    'clean with a finding' => [['scan_found' => 'X'] + SCAN_CLEAN, 'files_scan_found_check'],
    'tries below nothing' => [['scan_tries' => -1], 'files_scan_tries_check'],
]);

it('lets a state move only where it may', function (array $from, array $to, bool $may): void {
    $id = scanRow($from);
    $move = fn () => DB::transaction(fn () => DB::table('files')->where('id', $id)->update($to + ['scan_found' => null, 'scan_next_at' => null]));

    $may ? $move() : expect($move)->toThrow(QueryException::class, 'files_scan_moves');
    expect(DB::table('files')->find($id)->scan_state)->toBe($may ? $to['scan_state'] : $from['scan_state']);
})->with([
    'waiting to clean' => [['scan_state' => 'waiting'], SCAN_CLEAN, true],
    'waiting to refused' => [['scan_state' => 'waiting'], SCAN_REFUSED, true],
    'clean to waiting' => [SCAN_CLEAN, ['scan_state' => 'waiting', 'scan_next_at' => '2027-01-02 10:00:00+00'], true],
    'clean to refused' => [SCAN_CLEAN, SCAN_REFUSED, true],
    'waiting to could not be checked' => [['scan_state' => 'waiting'], SCAN_UNCHECKED, true],
    'could not be checked to clean' => [SCAN_UNCHECKED, SCAN_CLEAN, false],
    'refused to clean' => [SCAN_REFUSED, SCAN_CLEAN, false],
    'refused to waiting' => [SCAN_REFUSED, ['scan_state' => 'waiting', 'scan_next_at' => '2027-01-02 10:00:00+00'], false],
    'waiting to not needed' => [['scan_state' => 'waiting'], SCAN_OURS, false],
    'not needed to waiting' => [SCAN_OURS, ['scan_state' => 'waiting', 'scan_next_at' => '2027-01-02 10:00:00+00'], false],
]);

it('lets every other column of a refused file change, as the deletion does', function (): void {
    $id = scanRow(SCAN_REFUSED);

    expect(DB::table('files')->where('id', $id)->update(['deleted_at' => '2027-01-10 10:00:00+00', 'scan_state' => 'refused']))->toBe(1);
});

it('finds what waits and what was refused by an index', function (string $query, string $index): void {
    foreach (range(1, 200) as $number) {
        scanRow(SCAN_OURS);
    }
    scanRow();
    scanRow(SCAN_REFUSED);

    expect(IndexPlan::of($query))->toMatch("/(Index Scan using|Index Only Scan using|Bitmap Index Scan on) {$index}/");
})->with([
    ["SELECT id FROM files WHERE scan_state = 'waiting' AND deleted_at IS NULL AND scan_next_at <= now() ORDER BY scan_next_at, id LIMIT 50", 'files_scan_waiting_index'],
    ["SELECT id FROM files WHERE scan_state IN ('refused', 'unchecked') AND deleted_at IS NULL AND scanned_at < now() ORDER BY scanned_at, id LIMIT 50", 'files_scan_refused_index'],
]);

it('sorts the rows of before: what came from outside waits, what we made does not', function (): void {
    $migration = require database_path('migrations/2026_12_31_025060_add_the_scan_of_a_file.php');
    $migration->down();
    expect(Schema::hasColumn('files', 'scan_state'))->toBeFalse();
    $rows = [
        'the pdf of a doctor' => [['object_key' => 'doctor-credentials/a/1'], 'waiting'],
        'the original of a paper' => [['object_key' => 'persons/a/pages/2027/01/2'], 'waiting'],
        'a voice note' => [['object_key' => 'persons/a/2027/01/3', 'mime' => 'audio/mp4'], 'waiting'],
        'a file of the bank' => [['bucket' => 'clinical-docs', 'object_key' => 'bank-files/2027/01/4', 'mime' => 'application/octet-stream'], 'waiting'],
        'a page drawn again' => [['object_key' => 'persons/a/pages/2027/01/5', 'mime' => 'image/jpeg'], 'not_needed'],
        'a prescription' => [['bucket' => 'clinical-docs', 'object_key' => 'prescriptions/a/v1/6.pdf'], 'not_needed'],
        'a recording' => [['bucket' => 'recordings', 'object_key' => 'r/7', 'mime' => 'audio/ogg', 'encryption' => 'pieces'], 'not_needed'],
        'a deleted voice note' => [['object_key' => 'persons/a/2027/01/8', 'mime' => 'audio/mp4', 'deleted_at' => '2027-01-02 10:00:00+00'], 'waiting'],
    ];
    $ids = array_map(fn (array $row): string => scanRow($row[0]), $rows);
    $migration->up();

    foreach ($rows as $what => [, $state]) {
        expect(DB::table('files')->find($ids[$what])->scan_state)->toBe($state, $what);
    }
});

it('looks for its tables in a fixed place, whatever the session says', function (): void {
    $places = DB::table('pg_proc')->where('proname', 'files_scan_moves')->value('proconfig');

    expect($places)->toBe('{"search_path=pg_catalog, public, pg_temp"}');
});
