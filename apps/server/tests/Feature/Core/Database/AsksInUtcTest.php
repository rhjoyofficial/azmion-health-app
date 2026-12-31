<?php

declare(strict_types=1);

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The guard of tests/Support/AsksInUtc.php: a moment in Dhaka that is sent to the database is read six hours too late, so it fails the test.
 */

const UTC_GUARD_MOMENT = '2027-01-01 00:30:00';

it('sees a moment that is not in UTC, with its query and the line that asked', function (): void {
    $dhaka = CarbonImmutable::parse(UTC_GUARD_MOMENT, DhakaTime::ZONE);
    DB::table('setting_definitions')->where('created_at', '<', $dhaka)->count();
    Event::fake();
    DB::select('SELECT ?::timestamptz AS at', [$dhaka]);

    $seen = $this->takeNotAskedInUtc();
    expect($seen)->toHaveCount(2)
        ->and($seen[0])->toContain('2027-01-01 00:30:00 +06:00')->toContain('tests/Feature/Core/Database/AsksInUtcTest.php:')->toContain('"created_at" < ?')
        ->and($seen[1])->toContain('SELECT ?::timestamptz')
        ->and($this->takeNotAskedInUtc())->toBe([]);
});

it('lets the same moment pass in UTC, and a day as text', function (): void {
    $dhaka = CarbonImmutable::parse(UTC_GUARD_MOMENT, DhakaTime::ZONE);
    $at = DB::selectOne('SELECT ?::timestamptz AS at, ?::date AS day', [$dhaka->utc(), $dhaka->toDateString()]);

    expect(CarbonImmutable::parse($at->at)->equalTo($dhaka))->toBeTrue()->and($at->day)->toBe('2027-01-01')->and($this->takeNotAskedInUtc())->toBe([]);
});

it('would be read six hours too late, which is why the guard stands here', function (): void {
    $dhaka = CarbonImmutable::parse(UTC_GUARD_MOMENT, DhakaTime::ZONE);
    $at = CarbonImmutable::parse(DB::selectOne('SELECT ?::timestamptz AS at', [$dhaka])->at);

    expect($this->takeNotAskedInUtc())->toHaveCount(1)->and($dhaka->diffInHours($at))->toBe(6.0);
});
