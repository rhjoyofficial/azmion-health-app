<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Support\OpenHours;
use Illuminate\Support\Facades\DB;
use Tests\Support\SupportFixtures;

/*
 * "Call me back" and the one work list of the office (plan-WP-15 decision 23).
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
    $this->office = SupportFixtures::staff();
});

function wp15bCallAt(string $utc, ?string $note = null): mixed
{
    return SupportFixtures::post(test()->patient, '/app/support/call-backs', ['at' => $utc, 'note' => $note]);
}

it('offers what is left of today, tomorrow and the day after, inside our hours', function (string $now, array $times): void {
    $this->clock->set($now);
    $free = array_map(fn (array $one): array => [$one['from']->toIso8601ZuluString(), $one['to']->toIso8601ZuluString()], app(OpenHours::class)->callTimes());

    expect($free)->toBe($times);
})->with([
    'noon' => ['2027-01-15 06:00:00', [['2027-01-15T06:00:00Z', '2027-01-15T15:00:00Z'], ['2027-01-16T03:00:00Z', '2027-01-16T15:00:00Z'], ['2027-01-17T03:00:00Z', '2027-01-17T15:00:00Z']]],
    'after we close, before midnight' => ['2027-01-15 15:00:00', [['2027-01-16T03:00:00Z', '2027-01-16T15:00:00Z'], ['2027-01-17T03:00:00Z', '2027-01-17T15:00:00Z']]],
    'early in the morning' => ['2027-01-15 20:00:00', [['2027-01-16T03:00:00Z', '2027-01-16T15:00:00Z'], ['2027-01-17T03:00:00Z', '2027-01-17T15:00:00Z'], ['2027-01-18T03:00:00Z', '2027-01-18T15:00:00Z']]],
]);

it('puts a call-back on the list at the time the person chose, one at a time', function (): void {
    wp15bCallAt('2027-01-16T04:00:00Z', 'About my booking')->assertSessionHasNoErrors();
    wp15bCallAt('2027-01-16T05:00:00Z')->assertSessionHasErrors('at');

    $row = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'];
    expect($row)->toHaveCount(1)
        ->and([$row[0]['kind'], $row[0]['dueAt'], $row[0]['name'], $row[0]['phone'], $row[0]['isLate']])->toBe(['call_back', '2027-01-16T04:00:00Z', 'Rahima Begum', BdPhone::mask((string) $this->patient->phone_enc), false])
        ->and(json_encode($row))->not->toContain('About my booking')
        // The name of a person stood on the page.
        ->and(DB::table('access_logs')->where('subject_type', 'support_tasks')->where('user_id', $this->office->id)->count())->toBe(1)
        ->and(SupportFixtures::page($this->patient, '/app/support')['callBack'])->toBe(['at' => '2027-01-16T04:00:00Z', 'isOpen' => true]);
});

it('refuses a time when nobody of us is there', function (string $utc): void {
    wp15bCallAt($utc)->assertSessionHasErrors('at');
    expect(SupportTask::query()->count())->toBe(0);
})->with(['at night' => ['2027-01-15T18:00:00Z'], 'it is over' => ['2027-01-15T05:00:00Z'], 'in three days' => ['2027-01-18T04:00:00Z'], 'no time' => ['soon']]);

it('ends with the call: a word about it, the conversation closed, and the next one possible', function (): void {
    wp15bCallAt('2027-01-15T06:30:00Z');
    $task = SupportFixtures::task('call_back');
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => ''])->assertSessionHasErrors('note');
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => 'Explained the receipt'])->assertSessionHasNoErrors();

    expect($task->refresh()->status)->toBe('done')
        ->and($task->outcome_note_enc)->toContain('Explained the receipt')
        ->and($task->done_by)->toBe($this->office->id)
        ->and(SupportFixtures::chatOf($this->patient, 'call_back')->status)->toBe('closed');
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => false, 'note' => 'Again'])->assertSessionHasErrors('form');
    $this->clock->advance('1 minute');
    wp15bCallAt('2027-01-15T07:00:00Z')->assertSessionHasNoErrors();
});

it('tries three times, half an hour apart, and then tells the admins', function (): void {
    $admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    wp15bCallAt('2027-01-15T06:30:00Z');
    $task = SupportFixtures::task('call_back');
    foreach (['No answer', 'Line busy'] as $try => $note) {
        SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => false, 'note' => $note])->assertSessionHasNoErrors();
        expect([$task->refresh()->status, $task->tries, $task->due_at->toIso8601ZuluString()])->toBe(['open', $try + 1, $this->clock->now()->addMinutes(30)->toIso8601ZuluString()]);
        $this->clock->advance('30 minutes');
    }
    expect(DB::table('notifications')->where('template_key', 'staff.task_unreachable')->count())->toBe(0);
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => false, 'note' => 'Switched off'])->assertSessionHasNoErrors();

    expect([$task->refresh()->status, $task->tries])->toBe(['unreachable', 3])
        ->and($task->outcome_note_enc)->toContain('No answer')->toContain('Line busy')->toContain('Switched off')
        ->and(DB::table('notifications')->where('template_key', 'staff.task_unreachable')->pluck('user_id')->all())->toBe([$admin->id])
        ->and(SupportFixtures::page($this->patient, '/app/support')['callBack']['isOpen'])->toBeFalse();
});

it('gives a task to one of us and shows the other who has it', function (): void {
    $colleague = SupportFixtures::staff(['OPS'], 'Karim Office');
    wp15bCallAt('2027-01-15T06:30:00Z');
    $task = SupportFixtures::task('call_back');
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/take")->assertSessionHasNoErrors();
    SupportFixtures::post($colleague, "/admin/support/tasks/{$task->id}/take")->assertSessionHasErrors('form');

    expect(SupportFixtures::page($colleague, '/admin/support/tasks')['list']['data'][0]['handledBy'])->toBe('Nadia Office');
});

it('keeps the list from everybody without the right', function (): void {
    foreach ([['FIN'], ['CE'], ['ML']] as $roles) {
        SupportFixtures::get(SupportFixtures::staff($roles), '/admin/support/tasks')->assertForbidden();
    }
});
