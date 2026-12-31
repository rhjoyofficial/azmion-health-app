<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Support\Models\Complaint;
use Database\Factories\Support\ComplaintFactory;
use Tests\Support\AccessFixtures;
use Tests\Support\ReportFixtures as R;

/* The report of the complaints (plan-WP-24 decisions 6, 9 and 10): by topic, still open, in time or late. Never who, and never a word of one. */

beforeEach(function (): void {
    app()->setLocale('en');
    TestClock::install('2027-01-20 06:00:00');
    AccessFixtures::boot('2027-01-20 06:00:00');
});

/** @param  array<string, mixed>  $values */
function wp24a_complaint(string $cameAt, string $topic, array $values = []): Complaint
{
    return Complaint::factory()->create(['created_at' => $cameAt, 'category' => $topic, ...$values]);
}

function wp24a_answered(Complaint $complaint, string $at): Complaint
{
    $complaint->update(['status' => 'resolved', 'resolution_enc' => 'We spoke with everybody.', 'resolved_at' => $at]);
    ComplaintFactory::line($complaint, 'open', 'resolved', AccessFixtures::staff(['OPS'])->id, ['answer'], 'We spoke with everybody.');

    return $complaint;
}

it('is whole for operations and admins, sums for the medical lead and the approver', function (): void {
    $of = static fn (string $role): ?string => R::report('complaints')->sight(AccessFixtures::staff([$role]))?->value;

    expect(array_map($of, ['OPS', 'ADM', 'ML', 'APR', 'FIN', 'CE']))->toBe(['rows', 'rows', 'sums', 'sums', null, null]);
});

it('has a row for each complaint of the own list, and no other', function (): void {
    $admin = AccessFixtures::staff(['ADM']);
    $open = wp24a_complaint('2027-01-15T04:00:00Z', 'technical', ['due_at' => '2027-01-22T04:00:00Z']);
    $inTime = wp24a_answered(wp24a_complaint('2027-01-15T05:00:00Z', 'payment', ['due_at' => '2027-01-22T05:00:00Z']), '2027-01-17T05:00:00Z');
    $late = wp24a_answered(wp24a_complaint('2027-01-15T06:00:00Z', 'payment', ['due_at' => '2027-01-16T06:00:00Z']), '2027-01-19T06:00:00Z');
    wp24a_complaint('2027-01-14T17:59:59Z', 'payment');
    $read = R::read('complaints', $admin, '2027-01-15', '2027-01-15');

    R::holds('complaints', $read);
    expect(array_column($read['rows'], 'complaint'))->toBe([$open->number, $inTime->number, $late->number])
        ->and($read['sums'])->toBe(['came' => 3, 'open' => 1, 'in_time' => 1, 'late' => 1])
        ->and(array_column($read['rows'], 'days_needed'))->toBe([null, 2, 4]);

    $one = R::read('complaints', $admin, '2027-01-15', '2027-01-15', ['topic' => 'payment']);
    R::holds('complaints', $one);
    expect($one['sums']['came'])->toBe(2);
});

it('leaves out what the own list leaves out', function (): void {
    $ofUs = wp24a_complaint('2027-01-15T04:00:00Z', 'staff_conduct');
    $rows = static fn (string $role): array => array_column(R::read('complaints', AccessFixtures::staff([$role]), '2027-01-15', '2027-01-15')['rows'], 'complaint');

    expect($rows('ADM'))->toBe([$ofUs->number])->and($rows('OPS'))->toBe([]);
});

it('gives sums by month and topic, and hides the ends of a topic when one of them is small', function (): void {
    foreach (['technical' => 8, 'payment' => 6, 'refund' => 2] as $topic => $many) {
        for ($i = 0; $i < $many; $i++) {
            wp24a_complaint("2026-12-10T05:00:0{$i}Z", $topic, ['due_at' => '2027-01-30T05:00:00Z']);
        }
    }
    $read = R::read('complaints', AccessFixtures::staff(['APR']), '2026-12-01', '2026-12-31');
    $rows = array_combine(array_map(static fn (array $row): int => $row['came'] ?? 0, $read['rows']), $read['rows']);

    expect($read['rows'])->toHaveCount(3)->and($read['sums'])->toBe(['came' => 16])
        ->and($rows[8])->toMatchArray(['month' => '2026-12', 'came' => 8, 'open' => 8, 'in_time' => 0, 'late' => 0, 'days_average' => null])
        ->and($rows[0])->not->toHaveKeys(['came', 'open']);
});
