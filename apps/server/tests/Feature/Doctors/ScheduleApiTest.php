<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * The doctor app: /api/v1/doctor/me/schedule and /leaves (spec/05, plan-WP-11 route table). The same Actions as the console,
 * so the rules are proven there; here the doors, the versions and the shapes. The route lines are in routes/api-doctor.php,
 * a file of the lead. Now is Friday 15 January 2027, 12:00 in Dhaka; the doctor works on Sundays 09:00 to 11:00.
 */

const WP11D_API = '/api/v1/doctor/me';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = ScheduleFixtures::login($this->doctor);
    CalendarFixtures::block($this->doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
    $this->token = FlowsFixtures::bareToken($this->login, ['app:doctor']);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function wp11d_api(string $method, string $path, array $body = [], array $headers = [], ?string $token = null)
{
    auth()->forgetGuards();

    return test()->withToken($token ?? test()->token)->json($method, WP11D_API.$path, $body, $headers);
}

it('reads the plan with its version as the ETag, and saves against it', function (): void {
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    $read = wp11d_api('GET', '/schedule')->assertOk();
    expect($read->headers->get('ETag'))->toBe('W/"0"')
        ->and($read->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_keys($read->json()))->toBe(['version', 'blocks', 'kept_consults', 'specialities', 'default_slot_minutes', 'effective_from', 'max_blocks'])
        ->and($read->json('blocks.0'))->toBe(['weekday' => 7, 'start' => '09:00', 'end' => '11:00', 'slot_minutes' => 30, 'modes' => ['video', 'audio'],
            'speciality_id' => null, 'valid_from' => '2009-01-01', 'valid_to' => null]);

    $body = ['effective_from' => '2027-01-15', 'blocks' => [ScheduleFixtures::block(7, '10:00', '12:00')]];
    $saved = wp11d_api('PUT', '/schedule', $body, ['If-Match' => 'W/"0"'])->assertOk();
    expect($saved->headers->get('ETag'))->toBe('W/"1"')
        ->and($saved->json())->toBe(['version' => 1, 'times_added' => 10, 'times_removed' => 9,
            'kept_consults' => [['starts_at' => '2027-01-17T03:00:00Z', 'ends_at' => '2027-01-17T03:30:00Z', 'status' => 'booked']]]);

    $before = ScheduleFixtures::rows($this->doctor);
    wp11d_api('PUT', '/schedule', $body, ['If-Match' => 'W/"0"'])->assertStatus(412)->assertJsonPath('code', 'stale_write');
    wp11d_api('PUT', '/schedule', $body)->assertStatus(409)->assertJsonPath('code', 'stale_write');
    wp11d_api('PUT', '/schedule', ['effective_from' => '2027-01-15', 'blocks' => [ScheduleFixtures::block(7, '10:00', '10:20')]], ['If-Match' => 'W/"1"'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});

it('adds a leave once per key, with the consults that stand inside it, and takes it away', function (): void {
    CalendarFixtures::hold(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:30'));
    $body = ['kind' => 'leave', 'starts_at' => '2027-01-16T18:00:00Z', 'ends_at' => '2027-01-17T18:00:00Z', 'note' => 'Family'];
    $first = wp11d_api('POST', '/leaves', $body, ['Idempotency-Key' => '5b0c2f1e-8a43-4d0e-9d57-0a4f6f1c2b11'])->assertStatus(201);
    $second = wp11d_api('POST', '/leaves', $body, ['Idempotency-Key' => '5b0c2f1e-8a43-4d0e-9d57-0a4f6f1c2b11'])->assertStatus(201);

    $id = $first->json('leave.id');
    expect($second->json())->toEqual($first->json()) // the kept answer comes back with its members in another order
        ->and($first->json('leave'))->toBe(['id' => $id, 'kind' => 'leave', 'starts_at' => '2027-01-16T18:00:00Z', 'ends_at' => '2027-01-17T18:00:00Z', 'note' => 'Family',
            'slot_minutes' => null, 'modes' => null, 'speciality_id' => null, 'can_remove' => true])
        ->and($first->json('kept_consults'))->toBe([['starts_at' => '2027-01-17T03:30:00Z', 'ends_at' => '2027-01-17T04:00:00Z', 'status' => 'held']])
        ->and(DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->count())->toBe(1);

    wp11d_api('DELETE', "/leaves/{$id}")->assertOk()->assertJson(['version' => 2, 'kept_consults' => []]);
    wp11d_api('DELETE', "/leaves/{$id}")->assertNotFound();
});

it('takes a leave of 366 days and names the field of one that is a second longer', function (string $endsAt, int $status): void {
    $answer = wp11d_api('POST', '/leaves', ['kind' => 'leave', 'starts_at' => '2027-01-16T18:00:00Z', 'ends_at' => $endsAt], ['Idempotency-Key' => (string) Str::uuid()]);

    $answer->assertStatus($status);
    expect(array_keys($answer->json('errors') ?? []))->toBe($status === 201 ? [] : ['ends_at'])
        ->and(DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->count())->toBe($status === 201 ? 1 : 0);
})->with([
    '366 days' => ['2028-01-17T18:00:00Z', 201],
    'a second longer' => ['2028-01-17T18:00:01Z', 422],
    '59 seconds longer' => ['2028-01-17T18:00:59Z', 422],
]);

it('lists what is not over in pages, with the own notes only', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    foreach (['leave' => '17', 'blocked' => '18'] as $kind => $day) {
        foreach ([[$this->login, 'DOCTOR', '09:00'], [$staff, 'STAFF', '10:00']] as [$writer, $side, $at]) {
            CalendarFixtures::exception($this->doctor, $kind, "2027-01-{$day} {$at}", "2027-01-{$day} 10:30", ['created_by' => $writer->id, 'note' => "{$side}-{$kind}"]);
        }
    }
    CalendarFixtures::exception($this->doctor, 'leave', '2027-01-10 09:00', '2027-01-15 12:00');
    CalendarFixtures::exception(CalendarFixtures::doctor(), 'leave', '2027-01-17 09:00', '2027-01-17 12:00');

    $first = wp11d_api('GET', '/leaves?limit=3')->assertOk();
    $rest = wp11d_api('GET', '/leaves?limit=3&cursor='.$first->json('meta.next_cursor'))->assertOk();
    $rows = [...$first->json('data'), ...$rest->json('data')];
    expect($first->json('meta.has_more'))->toBeTrue()
        ->and(array_column($rows, 'note'))->toBe(['DOCTOR-leave', null, 'DOCTOR-blocked', null])
        ->and(array_column($rows, 'can_remove'))->toBe([true, true, false, false])
        ->and($first->getContent().$rest->getContent())->not->toContain('STAFF-');
});

it('opens to a doctor with a token of the doctor app and to nobody else', function (): void {
    $id = CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 09:00', '2027-01-17 10:00');
    $blocked = CalendarFixtures::exception($this->doctor, 'blocked', '2027-01-18 09:00', '2027-01-18 10:00');
    $routes = [['GET', '/schedule', []], ['PUT', '/schedule', ['effective_from' => '2027-01-15', 'blocks' => [], 'version' => 0]], ['GET', '/leaves', []],
        ['POST', '/leaves', ['kind' => 'leave', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00']], ['DELETE', "/leaves/{$id}", []]];
    $answers = fn (?string $token): array => array_values(array_unique(array_map(
        fn (array $route): int => wp11d_api($route[0], $route[1], $route[2], ['Idempotency-Key' => (string) Str::uuid()], $token)->getStatusCode(), $routes)));
    $before = ScheduleFixtures::rows($this->doctor);

    wp11d_api('DELETE', "/leaves/{$blocked}")->assertForbidden();
    expect($answers('nonsense'))->toBe([401])
        ->and($answers(FlowsFixtures::bareToken($this->login, ['app:patient'])))->toBe([403])
        ->and($answers(FlowsFixtures::bareToken(FlowsFixtures::patient(), ['app:patient'])))->toBe([403, 404]); // 404: the row of a doctor is not found by others
    $other = FlowsFixtures::bareToken(ScheduleFixtures::login(CalendarFixtures::doctor()), ['app:doctor']);
    wp11d_api('DELETE', "/leaves/{$id}", token: $other)->assertNotFound();
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});
