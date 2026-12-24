<?php

declare(strict_types=1);

use App\Core\Directory\DoctorFilters;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Support\DirectoryCursor;
use App\Modules\Doctors\Support\DoctorDirectoryQuery;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\DoctorDirectoryContract;

/*
 * The cursor of the public list of doctors (plan-WP-11 decision 48). It comes from an address anybody can type.
 */

const FEEC_ID = '0195b3c6-7f00-4000-8000-00000000abcd';

function feec_cursor(mixed ...$parts): string
{
    return rtrim(strtr(base64_encode((string) json_encode($parts)), '+/', '-_'), '=');
}

it('comes back as it was, for each sort, with and without a value', function (string $sort, string|int|null $key, bool $isBackward): void {
    $cursor = new DirectoryCursor($sort, $key, 'রহিম "O\'Neil" / Uddin', FEEC_ID, $isBackward);

    expect($cursor->encode())->toMatch('/\A[A-Za-z0-9_-]+\z/')
        ->and(DirectoryCursor::decode($cursor->encode(), $sort))->toEqual($cursor);
})->with([['free', '2027-01-15 08:00:00.123456', false], ['free', null, true], ['fee', 500, true], ['fee', null, false], ['name', null, false]]);

it('is no cursor at all when any part is not exactly right', function (string $given): void {
    expect(DirectoryCursor::decode($given, 'free'))->toBeNull();
})->with([
    'empty' => '', 'no base64' => '%%%', 'no JSON' => 'aGVsbG8', 'an object' => rtrim(base64_encode('{"a":1}'), '='), 'too long' => str_repeat('a', 2_001),
    'four parts' => feec_cursor('free', null, 'A', FEEC_ID), 'six parts' => feec_cursor('free', null, 'A', FEEC_ID, 'n', 1),
    'another sort' => feec_cursor('fee', null, 'A', FEEC_ID, 'n'), 'another direction' => feec_cursor('free', null, 'A', FEEC_ID, 'x'),
    'infinity' => feec_cursor('free', 'infinity', 'A', FEEC_ID, 'n'), 'a day that is not there' => feec_cursor('free', '2027-02-30 08:00:00.000000', 'A', FEEC_ID, 'n'),
    'an hour that is not there' => feec_cursor('free', '2027-02-20 25:00:00.000000', 'A', FEEC_ID, 'n'), 'a time with a tail' => feec_cursor('free', "2027-02-20 08:00:00.000000\n", 'A', FEEC_ID, 'n'),
    'a number as time' => feec_cursor('free', 5, 'A', FEEC_ID, 'n'), 'no name' => feec_cursor('free', null, '', FEEC_ID, 'n'), 'a name of 121' => feec_cursor('free', null, str_repeat('ব', 121), FEEC_ID, 'n'),
    'a null byte in the name' => feec_cursor('free', null, "A\0", FEEC_ID, 'n'), 'a list as name' => feec_cursor('free', null, ['A'], FEEC_ID, 'n'),
    'no id' => feec_cursor('free', null, 'A', '42', 'n'), 'an id with a tail' => feec_cursor('free', null, 'A', FEEC_ID."\n", 'n'),
]);

it('takes a fee only as a whole number that is not below nothing', function (mixed $key): void {
    expect(DirectoryCursor::decode(feec_cursor('fee', $key, 'A', FEEC_ID, 'n'), 'fee'))->toBeNull();
})->with(['text' => '500', 'negative' => -1, 'part of a taka' => 500.5, 'larger than the database holds' => 1e30]);

it('holds only what stood on the first or the last card that was SHOWN, never the row that was left out', function (string $sort): void {
    TestClock::install(DoctorDirectoryContract::NOW);
    $world = new DatabaseDoctorWorld;
    foreach (['Aleya', 'Bimal', 'Chitra', 'Dipa'] as $i => $name) {
        $ids[$name] = $world->publicDoctor($name, DoctorDirectoryContract::at('+'.($i + 1).' hours'));
    }
    $query = app(DoctorDirectoryQuery::class);
    $first = $query->page(new DoctorFilters, null, 2, $sort);
    $second = $query->page(new DoctorFilters, $first['next'], 1, $sort);
    $next = DirectoryCursor::decode($first['next'], $sort);
    $prev = DirectoryCursor::decode($second['prev'], $sort);

    expect([$next?->name, $next?->id, $next?->isBackward])->toBe(['Bimal', $ids['Bimal'], false])
        ->and([$prev?->name, $prev?->id, $prev?->isBackward])->toBe(['Chitra', $ids['Chitra'], true])
        ->and(base64_decode(strtr((string) $first['next'], '-_', '+/')))->not->toContain('Chitra')->not->toContain($ids['Chitra']);
})->with(['free', 'name']);
