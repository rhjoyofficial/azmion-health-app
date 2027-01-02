<?php

declare(strict_types=1);

use Cron\CronExpression;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * A lock without a time of its own lasts a day. When the scheduler is killed while it holds one, a job that runs every minute stands
 * still until tomorrow, and nothing fails: no reminder, no ring, no refund. So the lock of everything that runs often ends by itself,
 * a little after the job would have ended (plan-WP-26, part 26h).
 */

/** What a worker gives a job that names no limit of its own (config/horizon.php). */
const LOCKS_USUAL_SECONDS = 60;

/** @return list<Event> what runs more often than every half hour */
function locksOften(): array
{
    return array_values(array_filter(app(Schedule::class)->events(),
        fn (Event $event): bool => $event->isRepeatable() || preg_match('#\A(\*|\*/[1-9]|\*/1[05]|[0-9]+(,[0-9]+){2,}) #', $event->getExpression()) === 1));
}

function locksSeconds(Event $event): int
{
    $job = (string) $event->description;

    return class_exists($job) ? (int) ((new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? LOCKS_USUAL_SECONDS) : LOCKS_USUAL_SECONDS;
}

test('every lock of a job that runs often ends by itself, soon after the job', function (): void {
    $often = locksOften();
    $wrong = [];
    foreach ($often as $event) {
        $name = $event instanceof CallbackEvent ? (string) $event->description : (string) $event->command;
        $seconds = locksSeconds($event);
        if (! $event->withoutOverlapping) {
            // Without a lock of the scheduler the job holds one itself, and that one has an end too.
            $until = class_exists($name) && is_subclass_of($name, ShouldBeUnique::class) ? (new ReflectionClass($name))->getDefaultProperties()['uniqueFor'] ?? 0 : 0;
            if ($until <= 0 || $until > 2 * max($seconds, LOCKS_USUAL_SECONDS)) {
                $wrong[] = "{$name}: no lock with an end";
            }
        } elseif ($event->expiresAt * 60 <= $seconds || $event->expiresAt > max(10, intdiv($seconds, 60) + 5)) {
            $wrong[] = "{$name}: {$event->expiresAt} minutes for a job of {$seconds} seconds";
        }
    }

    expect(count($often))->toBeGreaterThan(40)->and($wrong)->toBe([]);
});

/** The shortest time in minutes from one turn of this line to the next, over its next thirty turns. */
function locksMinutesToNextTurn(Event $event): int
{
    $cron = new CronExpression($event->getExpression());
    $at = new DateTimeImmutable('2027-01-01 00:00:00');
    $gaps = [];
    for ($turn = 0; $turn < 30; $turn++) {
        $next = DateTimeImmutable::createFromMutable($cron->getNextRunDate($at, 0, $turn === 0));
        $gaps[] = intdiv($next->getTimestamp() - $at->getTimestamp(), 60);
        $at = $next;
    }

    return min(array_slice($gaps, 1));
}

// A lock is taken some seconds after the full minute. One that lasts exactly until the next turn is still there then, and that turn is lost.
test('every other lock ends before the next turn of its job, also when the scheduler was killed while it held it', function (): void {
    $often = locksOften();
    $seldom = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => ! in_array($event, $often, true)));
    $wrong = [];
    foreach ($seldom as $event) {
        $name = $event instanceof CallbackEvent ? (string) $event->description : (string) $event->command;
        $gap = locksMinutesToNextTurn($event);
        if ($event->withoutOverlapping && $event->expiresAt >= $gap) {
            $wrong[] = "{$name}: a lock of {$event->expiresAt} minutes, the next turn is {$gap} minutes away";
        }
        if (class_exists($name) && is_subclass_of($name, ShouldBeUnique::class)) {
            $seconds = (int) ((new ReflectionClass($name))->getDefaultProperties()['uniqueFor'] ?? 0);
            if ($seconds <= 0 || $seconds >= 60 * $gap) {
                $wrong[] = "{$name}: its own lock of {$seconds} seconds, the next turn is {$gap} minutes away";
            }
        }
    }

    expect(count($seldom))->toBeGreaterThan(60)->and($wrong)->toBe([]);
});
