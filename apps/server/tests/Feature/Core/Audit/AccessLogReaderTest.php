<?php

declare(strict_types=1);

use App\Core\Audit\AccessLogReader;
use App\Core\Database\Partitions;
use App\Core\Http\ListQuery;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * plan-WP-08 decision 20: the only reader of access_logs, for "who opened my record". It gives when, whose record, who as a
 * label and a role, and the basis; never the item, the address or the emergency id. An account nobody names has no label:
 * the end of its id, which a staff trail shows, is not for a patient.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    app(Partitions::class)->ensure('access_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));
});

function alrRow(string $personId, string $userId, string $basis, int $minutesAgo): string
{
    $id = strtolower((string) Str::uuid7());
    DB::table('access_logs')->insert([
        'id' => $id, 'occurred_at' => CarbonImmutable::now()->subMinutes($minutesAgo)->format('Y-m-d H:i:s.uP'), 'user_id' => $userId, 'role' => 'doc',
        'person_id' => $personId, 'subject_type' => 'consults', 'subject_id' => strtolower((string) Str::uuid7()), 'basis' => $basis, 'ip' => '203.0.113.7',
    ]);

    return $id;
}

function alrList(array $query = []): ListQuery
{
    return ListQuery::from(Request::create('/x', 'GET', $query));
}

it('lists the openings of these people by somebody else, the newest first, and nothing more than who, when and why', function (): void {
    $own = User::factory()->create();
    [$karim, $tuni, $other] = [Person::factory()->create(['user_id' => $own->id, 'display_name' => 'Karim Ali']), Person::factory()->dependant()->create(), Person::factory()->create()];
    $doctor = User::factory()->create();
    $old = alrRow($tuni->id, $own->id, 'acting_for', 30);
    $new = alrRow($karim->id, $doctor->id, 'consult', 5);
    alrRow($karim->id, $own->id, 'own', 4);
    alrRow($karim->id, $own->id, 'staff_permission', 3);
    alrRow($other->id, $doctor->id, 'consult', 2);

    $page = app(AccessLogReader::class)->forPeople([$karim->id => $own->id, $tuni->id => null], alrList());

    expect(array_column($page->data, 'id'))->toBe([$new, $old])
        ->and(array_keys($page->data[0]))->toBe(['id', 'occurred_at', 'person_id', 'viewer_label', 'viewer_role', 'basis'])
        ->and($page->data[0]['person_id'])->toBe($karim->id)
        ->and($page->data[0]['viewer_role'])->toBe('doc')
        ->and($page->data[0]['basis'])->toBe('consult')
        ->and(array_column($page->data, 'viewer_label'))->toBe([null, 'Karim Ali'])
        ->and($page->data[0]['occurred_at']->equalTo(CarbonImmutable::now()->subMinutes(5)))->toBeTrue();
});

it('leaves an opening written as the person\'s own out, also when it is not told who the person\'s user is', function (): void {
    $user = User::factory()->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    alrRow($person->id, $user->id, 'own', 5);
    $other = alrRow($person->id, User::factory()->create()->id, 'share', 6);

    expect(array_column(app(AccessLogReader::class)->forPeople([$person->id => null], alrList())->data, 'id'))->toBe([$other]);
});

it('gives nothing for nobody, and pages by cursor', function (): void {
    $person = Person::factory()->create();
    $doctor = User::factory()->create();
    $ids = array_map(fn (int $minutes): string => alrRow($person->id, $doctor->id, 'consult', $minutes), [1, 2, 3]);
    $reader = app(AccessLogReader::class);

    $first = $reader->forPeople([$person->id => null], alrList(['limit' => '2']));

    expect($reader->forPeople([], alrList())->data)->toBe([])
        ->and(array_column($first->data, 'id'))->toBe([$ids[0], $ids[1]])
        ->and($first->meta['next_cursor'] ?? null)->toBeString()
        ->and(array_column($reader->forPeople([$person->id => null], alrList(['limit' => '2', 'cursor' => $first->meta['next_cursor']]))->data, 'id'))->toBe([$ids[2]]);
});
