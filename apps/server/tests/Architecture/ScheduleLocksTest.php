<?php

declare(strict_types=1);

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
