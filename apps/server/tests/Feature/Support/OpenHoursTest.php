<?php

declare(strict_types=1);

use App\Modules\Support\Jobs\AlarmClockJob;
use App\Modules\Support\Support\OpenHours;
use Illuminate\Support\Facades\DB;
use Tests\Support\RunningClock;
use Tests\Support\SupportFixtures;

/*
 * Are we open (plan-WP-15 decisions 22 and 34)? With a clock that runs on between two readings, as the real one does. Our hours are
 * 9 to 21 in Dhaka, which is 03:00 to 15:00 here.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
});

it('is open by day and closed by night while the clock runs', function (string $at, bool $isOpen, ?string $next): void {
    RunningClock::install($at);
    $hours = app(OpenHours::class);

    expect($hours->isOpen())->toBe($isOpen);
    if ($next !== null) {
        expect($hours->nextStart()->toIso8601ZuluString())->toBe($next);
    }
})->with([
    'a second before we open' => ['2027-01-15 02:59:59', false, '2027-01-15T03:00:00Z'],
    'the moment we open' => ['2027-01-15 03:00:00', true, null],
    'noon' => ['2027-01-15 06:00:00', true, null],
    'a second before we close' => ['2027-01-15 14:59:59', true, null],
    'the moment we close' => ['2027-01-15 15:00:00', false, '2027-01-16T03:00:00Z'],
    'after midnight in Dhaka' => ['2027-01-15 20:00:00', false, '2027-01-16T03:00:00Z'],
]);

it('takes one reading for one answer, so a decision never stands on two days', function (Closure $ask): void {
    // A reading takes an hour here: a second one would stand in another part of the day.
    $clock = RunningClock::install('2027-01-15 16:30:00', 3_600_000_000);
    $ask(app(OpenHours::class));

    expect($clock->readings)->toBe(1);
})->with([
    'is it open' => [fn (OpenHours $hours): bool => $hours->isOpen()],
    'when next' => [fn (OpenHours $hours): mixed => $hours->nextStart()],
    'when may we call' => [fn (OpenHours $hours): array => $hours->callTimes()],
]);

it('gives the office a quarter of an hour for a danger word by day, though the clock runs', function (): void {
    $patient = SupportFixtures::patient();
    SupportFixtures::post($patient, '/app/support/messages', ['body' => 'chest pain'])->assertSessionHasNoErrors();
    RunningClock::install('2027-01-15 06:15:30');
    AlarmClockJob::dispatchSync();

    expect(DB::table('support_tasks')->where('kind', 'danger_message')->count())->toBe(1)
        ->and(SupportFixtures::task('danger_message')->due_at->toIso8601ZuluString())->toBe('2027-01-15T06:30:30Z');
});

it('says on the page that somebody reads now', function (): void {
    $patient = SupportFixtures::patient();
    SupportFixtures::in($patient);
    RunningClock::install('2027-01-15 06:00:00');

    expect(SupportFixtures::page($patient, '/app/support')['isOpen'])->toBeTrue();
});
