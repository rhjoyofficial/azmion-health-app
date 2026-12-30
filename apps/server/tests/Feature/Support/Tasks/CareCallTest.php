<?php

declare(strict_types=1);

use App\Modules\Support\Actions\Tasks\OpenCareCall;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Jobs\AlarmClockJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

/*
 * "Call this patient" after a doctor could not come (plan-WP-19 decision 19) stands on the one work list of the office as every other task
 * (plan-WP-15 decision 23): with its source, once, and due when somebody is there to call.
 */

beforeEach(function (): void {
    // 12:00 in Dhaka: the office is open.
    $this->clock = SupportFixtures::boot();
    SupportFixtures::staff(['ADM'], 'Ada Admin');
    $patient = SupportFixtures::patient();
    [$booking] = ComplaintFixtures::visit($patient);
    $this->open = function (string $intervention = '0191b1c0-0000-7000-8000-000000000001') use ($patient, $booking): string {
        app()->forgetScopedInstances();

        return app(OpenCareCall::class)->handle($intervention, ComplaintFixtures::person($patient)->id, $booking->id);
    };
    $this->task = fn (string $id): array => (array) DB::table('support_tasks')->where('id', $id)->sole(['kind', 'status', 'source_type', 'source_id', 'due_at']);
    $this->late = function (): int {
        app()->forgetScopedInstances();
        app()->call([new AlarmClockJob, 'handle']);

        return DB::table('notifications')->where('template_key', AlarmClockJob::LATE)->count();
    };
});

it('is due at once while the office is open, and names the emergency it came from', function (): void {
    expect(($this->task)(($this->open)()))->toBe(['kind' => TaskKind::CareCall->value, 'status' => 'open', 'source_type' => 'intervention',
        'source_id' => '0191b1c0-0000-7000-8000-000000000001', 'due_at' => '2027-01-15 06:00:00+00']);
});

it('waits at night until the office opens, and tells nobody before that it is late', function (): void {
    // 02:00 in Dhaka.
    $this->clock->set('2027-01-15 20:00:00');
    $id = ($this->open)();
    $opens = DB::table('support_tasks')->where('id', $id)->value('due_at');

    $this->clock->set('2027-01-15 21:00:00');
    expect($opens)->toBeGreaterThan('2027-01-15 21:00:00')->toStartWith('2027-01-16 ')->and(($this->late)())->toBe(0);

    $this->clock->set('2027-01-16 07:00:00');
    expect(($this->late)())->toBe(1);
});

it('gives the office fifteen minutes before the admins hear that the call is late', function (string $opened, string $due): void {
    $this->clock->set($opened);
    ($this->open)();

    $this->clock->set($due);
    $this->clock->advance('14 minutes');
    expect(($this->late)())->toBe(0);

    $this->clock->advance('2 minutes');
    expect(($this->late)())->toBe(1)->and(($this->late)())->toBe(1);
})->with([
    'opened by day, due at once' => ['2027-01-15 06:00:00', '2027-01-15 06:00:00'],
    'opened at night, due when we open at 09:00 in Dhaka' => ['2027-01-15 20:00:00', '2027-01-16 03:00:00'],
]);

it('is one task for one emergency, however often it is told, and leaves a line in the audit trail', function (): void {
    $first = ($this->open)();

    expect(($this->open)())->toBe($first)->and(($this->open)('0191b1c0-0000-7000-8000-000000000002'))->not->toBe($first)
        ->and(DB::table('support_tasks')->where('kind', TaskKind::CareCall->value)->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'support.task_opened')->count())->toBe(2);
});
