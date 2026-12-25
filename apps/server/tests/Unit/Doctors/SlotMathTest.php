<?php

declare(strict_types=1);

use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Support\SlotMath;
use Carbon\CarbonImmutable;

/*
 * The slot rule in plain PHP (plan-WP-11 decisions 33 and 38). No database: SlotRuleAgreesTest compares it with the SQL.
 * Times are Dhaka wall clock. 17 January 2027 is a Sunday (ISO weekday 7).
 */

const WP11C_GP = '00000000-0000-7000-8000-000000000001';
const WP11C_DOCTOR = '00000000-0000-7000-8000-0000000000d1';

/** A Sunday block of two half-hour consults, 09:00 to 10:00; $values over that. */
function wp11cBlock(array $values = []): array
{
    return ['id' => 'block-1', 'weekday' => 7, 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'slot_minutes' => 30, 'modes' => ['video', 'audio'],
        'speciality_id' => null, 'valid_from' => '2009-01-01', 'valid_to' => null, ...$values];
}

function wp11cException(string $kind, string $from, string $to, array $values = []): array
{
    return ['id' => 'exception-'.$from, 'kind' => $kind, 'starts_at' => DhakaTime::fromDhaka($from), 'ends_at' => DhakaTime::fromDhaka($to),
        'slot_minutes' => $kind === 'extra_hours' ? 30 : null, 'modes' => $kind === 'extra_hours' ? ['video', 'audio'] : null, 'speciality_id' => null, ...$values];
}

function wp11cFee(string $mode, array $values = []): array
{
    return ['speciality_id' => WP11C_GP, 'booking_kind' => 'scheduled', 'mode' => $mode, 'doctor_id' => null,
        'valid_from' => CarbonImmutable::parse('2009-01-01', 'UTC'), 'valid_to' => null, ...$values];
}

/** @return list<string> the wanted start times, "MM-DD HH:MM" in Dhaka time */
function wp11cStarts(array $plan, string $from = '2027-01-17', string $to = '2027-01-17', string $now = '2027-01-15 12:00'): array
{
    return array_map(fn (array $slot): string => DhakaTime::toDhaka($slot['starts_at'])->format('m-d H:i'), wp11cWanted($plan, $from, $to, $now));
}

function wp11cWanted(array $plan, string $from = '2027-01-17', string $to = '2027-01-17', string $now = '2027-01-15 12:00'): array
{
    return SlotMath::wanted([
        'doctor_id' => WP11C_DOCTOR, 'primary' => WP11C_GP, 'valid_until' => '2030-12-31', 'blocks' => [], 'exceptions' => [], 'shifts' => [],
        'fees' => [wp11cFee('video'), wp11cFee('audio')], ...$plan,
    ], $from, $to, DhakaTime::fromDhaka($now));
}

it('turns the wall clock into moments, with the last consult ending when the block ends', function (): void {
    $slots = wp11cWanted(['blocks' => [wp11cBlock()]]);

    expect($slots)->toHaveCount(2)
        ->and($slots[0]['starts_at']->toIso8601ZuluString())->toBe('2027-01-17T03:00:00Z')
        ->and($slots[1]['starts_at']->toIso8601ZuluString())->toBe('2027-01-17T03:30:00Z')
        ->and($slots[1]['ends_at']->toIso8601ZuluString())->toBe('2027-01-17T04:00:00Z')
        ->and($slots[0]['modes'])->toBe(['audio', 'video'])
        ->and($slots[0]['speciality_id'])->toBe(WP11C_GP)
        ->and($slots[0]['template_id'])->toBe('block-1');
});

it('counts the weekday and the day borders in Dhaka, not in UTC', function (): void {
    // 00:00 to 01:00 on Sunday in Dhaka is still Saturday in UTC; 23:00 to 24:00 ends exactly at the next midnight.
    $plan = ['blocks' => [wp11cBlock(['start_time' => '00:00:00', 'end_time' => '01:00:00']), wp11cBlock(['id' => 'block-2', 'start_time' => '23:00:00', 'end_time' => '24:00:00'])]];

    expect(wp11cStarts($plan))->toBe(['01-17 00:00', '01-17 00:30', '01-17 23:00', '01-17 23:30'])
        ->and(wp11cStarts($plan, '2027-01-16', '2027-01-16'))->toBe([])
        ->and(wp11cStarts($plan, '2027-01-18', '2027-01-23'))->toBe([]);
});

it('wants nothing that has started, and nothing of a day before today', function (): void {
    $plan = ['blocks' => [wp11cBlock()]];

    expect(wp11cStarts($plan, now: '2027-01-17 09:00'))->toBe(['01-17 09:30'])
        ->and(wp11cStarts($plan, now: '2027-01-17 08:59'))->toBe(['01-17 09:00', '01-17 09:30'])
        ->and(wp11cStarts($plan, '2027-01-10', '2027-01-17'))->toBe(['01-17 09:00', '01-17 09:30']);
});

it('follows the days a block is valid', function (): void {
    expect(wp11cStarts(['blocks' => [wp11cBlock(['valid_from' => '2027-01-18'])]], '2027-01-17', '2027-01-24'))->toBe(['01-24 09:00', '01-24 09:30'])
        ->and(wp11cStarts(['blocks' => [wp11cBlock(['valid_to' => '2027-01-17'])]], '2027-01-17', '2027-01-24'))->toBe(['01-17 09:00', '01-17 09:30']);
});

it('ends with the registration: its last day counts whole, the day after not at all', function (): void {
    $plan = ['blocks' => [wp11cBlock()], 'valid_until' => '2027-01-24'];

    expect(wp11cStarts($plan, '2027-01-17', '2027-02-10'))->toBe(['01-17 09:00', '01-17 09:30', '01-24 09:00', '01-24 09:30'])
        ->and(wp11cStarts(['valid_until' => '2027-01-23'] + $plan, '2027-01-17', '2027-02-10'))->toBe(['01-17 09:00', '01-17 09:30'])
        ->and(wp11cStarts(['valid_until' => null] + $plan, '2027-01-17', '2027-02-10'))->toBe([]);
});

it('gives extra hours their own times, and stops a consult that would run past the last day of the registration', function (): void {
    $plan = ['exceptions' => [wp11cException('extra_hours', '2027-01-17 23:00', '2027-01-18 01:10')]];

    expect(wp11cStarts($plan, '2027-01-17', '2027-01-18'))->toBe(['01-17 23:00', '01-17 23:30', '01-18 00:00', '01-18 00:30'])
        ->and(wp11cStarts($plan, '2027-01-18', '2027-01-18'))->toBe(['01-18 00:00', '01-18 00:30'])
        ->and(wp11cStarts($plan + ['valid_until' => '2027-01-17'], '2027-01-17', '2027-01-18'))->toBe(['01-17 23:00', '01-17 23:30']);

    $offGrid = ['exceptions' => [wp11cException('extra_hours', '2027-01-17 23:15', '2027-01-18 01:15')], 'valid_until' => '2027-01-17'];
    expect(wp11cStarts($offGrid, '2027-01-17', '2027-01-18'))->toBe(['01-17 23:15']);
});

it('cuts a leave, a break and a staff block out, to the minute and across midnight', function (string $kind): void {
    $late = wp11cBlock(['start_time' => '22:00:00', 'end_time' => '24:00:00']);
    $early = wp11cBlock(['id' => 'block-2', 'weekday' => 1, 'start_time' => '00:00:00', 'end_time' => '02:00:00']);

    expect(wp11cStarts(['blocks' => [$late, $early], 'exceptions' => [wp11cException($kind, '2027-01-17 23:00', '2027-01-18 01:00')]], '2027-01-17', '2027-01-18'))
        ->toBe(['01-17 22:00', '01-17 22:30', '01-18 01:00', '01-18 01:30'])
        // One minute inside a consult takes that consult.
        ->and(wp11cStarts(['blocks' => [$late, $early], 'exceptions' => [wp11cException($kind, '2027-01-17 22:59', '2027-01-18 01:01')]], '2027-01-17', '2027-01-18'))
        ->toBe(['01-17 22:00', '01-18 01:30']);
})->with(['leave', 'break', 'blocked']);

it('leaves out the hours of a live shift, and only of a live one', function (string $status, bool $published, array $starts): void {
    $shift = ['starts_at' => DhakaTime::fromDhaka('2027-01-17 09:30'), 'ends_at' => DhakaTime::fromDhaka('2027-01-17 13:00'), 'status' => $status, 'published' => $published];

    expect(wp11cStarts(['blocks' => [wp11cBlock()], 'shifts' => [$shift]]))->toBe($starts);
})->with([
    'published' => ['planned', true, ['01-17 09:00']],
    'running' => ['active', true, ['01-17 09:00']],
    'draft' => ['planned', false, ['01-17 09:00', '01-17 09:30']],
    'cancelled' => ['cancelled', true, ['01-17 09:00', '01-17 09:30']],
]);

it('gives a slot only the modes that have a scheduled price now, and none when no mode has one', function (): void {
    $modes = fn (array $fees): array => array_column(wp11cWanted(['blocks' => [wp11cBlock(['end_time' => '09:30:00'])], 'fees' => $fees]), 'modes');
    $now = DhakaTime::fromDhaka('2027-01-15 12:00');

    expect($modes([wp11cFee('video')]))->toBe([['video']])
        ->and($modes([]))->toBe([])
        ->and($modes([wp11cFee('video', ['booking_kind' => 'instant'])]))->toBe([])
        ->and($modes([wp11cFee('video', ['speciality_id' => 'another'])]))->toBe([])
        ->and($modes([wp11cFee('video', ['doctor_id' => 'another'])]))->toBe([])
        ->and($modes([wp11cFee('video', ['doctor_id' => WP11C_DOCTOR])]))->toBe([['video']])
        ->and($modes([wp11cFee('video', ['valid_from' => $now->addSecond()])]))->toBe([])
        ->and($modes([wp11cFee('video', ['valid_from' => $now])]))->toBe([['video']])
        ->and($modes([wp11cFee('video', ['valid_to' => $now])]))->toBe([]);
});

it('takes the speciality of the block, else the primary, else wants nothing', function (): void {
    $fees = [wp11cFee('video'), wp11cFee('video', ['speciality_id' => 'skin'])];

    expect(array_column(wp11cWanted(['blocks' => [wp11cBlock(['speciality_id' => 'skin'])], 'fees' => $fees]), 'speciality_id'))->toBe(['skin', 'skin'])
        ->and(wp11cWanted(['blocks' => [wp11cBlock()], 'fees' => $fees, 'primary' => null]))->toBe([]);
});

it('offers nothing in a speciality that is switched off, the primary or another one', function (): void {
    $plan = [
        'blocks' => [wp11cBlock(['end_time' => '09:30:00']), wp11cBlock(['id' => 'block-2', 'start_time' => '10:00:00', 'end_time' => '10:30:00', 'speciality_id' => 'skin'])],
        'exceptions' => [wp11cException('extra_hours', '2027-01-17 20:00', '2027-01-17 20:30', ['speciality_id' => 'skin'])],
        'fees' => [wp11cFee('video'), wp11cFee('video', ['speciality_id' => 'skin'])],
    ];

    expect(wp11cStarts($plan))->toBe(['01-17 09:00', '01-17 10:00', '01-17 20:00'])
        ->and(wp11cStarts($plan + ['switched_off' => ['skin']]))->toBe(['01-17 09:00'])
        ->and(wp11cStarts($plan + ['switched_off' => [WP11C_GP]]))->toBe(['01-17 10:00', '01-17 20:00']);
});

it('offers nothing in a speciality the doctor does not have, in a block or in extra hours', function (): void {
    $plan = [
        'blocks' => [wp11cBlock(['end_time' => '09:30:00']), wp11cBlock(['id' => 'block-2', 'start_time' => '10:00:00', 'end_time' => '10:30:00', 'speciality_id' => 'skin'])],
        'exceptions' => [wp11cException('extra_hours', '2027-01-17 20:00', '2027-01-17 20:30', ['speciality_id' => 'skin'])],
        'fees' => [wp11cFee('video'), wp11cFee('video', ['speciality_id' => 'skin'])],
    ];

    expect(wp11cStarts($plan + ['specialities' => [WP11C_GP, 'skin']]))->toBe(['01-17 09:00', '01-17 10:00', '01-17 20:00'])
        ->and(wp11cStarts($plan + ['specialities' => [WP11C_GP]]))->toBe(['01-17 09:00']);
});

it('keeps the weekly plan before extra hours when two rows overlap', function (): void {
    $slots = wp11cWanted(['blocks' => [wp11cBlock()], 'exceptions' => [wp11cException('extra_hours', '2027-01-17 08:45', '2027-01-17 10:45')]]);

    expect(array_map(fn (array $slot): array => [DhakaTime::toDhaka($slot['starts_at'])->format('H:i'), $slot['template_id']], $slots))
        ->toBe([['09:00', 'block-1'], ['09:30', 'block-1'], ['10:15', null]]);
});

it('reads a time the clock jumped over with the offset from before, as PostgreSQL does (19 June 2009, a Friday)', function (): void {
    // 23:00 became 24:00: 23:00 and 23:30 do not exist and land on 00:00 and 00:30 of Saturday, where Saturday has its own.
    $friday = wp11cBlock(['weekday' => 5, 'start_time' => '22:30:00', 'end_time' => '24:00:00']);
    $saturday = wp11cBlock(['id' => 'block-2', 'weekday' => 6, 'start_time' => '00:30:00', 'end_time' => '01:30:00']);

    $moments = array_map(fn (array $slot): array => [$slot['starts_at']->toIso8601ZuluString(), $slot['template_id']],
        wp11cWanted(['blocks' => [$friday, $saturday]], '2009-06-19', '2009-06-20', '2009-06-18 12:00'));

    expect($moments)->toBe([
        ['2009-06-19T16:30:00Z', 'block-1'], ['2009-06-19T17:00:00Z', 'block-1'], ['2009-06-19T17:30:00Z', 'block-1'], ['2009-06-19T18:00:00Z', 'block-2'],
    ]);
});

it('takes the second of two equal wall-clock times (31 December 2009, a Thursday)', function (): void {
    // 24:00 became 23:00: 23:00 exists at 16:00 and at 17:00 UTC.
    $slots = wp11cWanted(['blocks' => [wp11cBlock(['weekday' => 4, 'start_time' => '22:30:00', 'end_time' => '24:00:00'])]], '2009-12-31', '2009-12-31', '2009-12-30 12:00');

    expect(array_map(fn (array $slot): string => $slot['starts_at']->toIso8601ZuluString(), $slots))
        ->toBe(['2009-12-31T15:30:00Z', '2009-12-31T17:00:00Z', '2009-12-31T17:30:00Z']);
});
