<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use Illuminate\Bus\Queueable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Queue as OnQueue;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule as Nightly;

/**
 * Planted code for the rule "every queue the code names is read by a Horizon supervisor"
 * (tests/Architecture/QueuesTest.php). Never run: the rule's own test reads this file as text (and loads its classes,
 * to see which are queued). It must report every line marked NAMES with that queue, every line marked BAD with none,
 * and no other line.
 */
enum QueueNamesList: string
{
    case Slow = 'slow';
}

#[Tries(3), OnQueue('attribute')] // NAMES: attribute
final class QueueNames implements ShouldQueue
{
    use Queueable;

    private const string NAME = 'constant';

    public string $broadcastQueue = 'broadcast'; // NAMES: broadcast

    public function __construct(object $job, string $name)
    {
        $this->onQueue('literal'); // NAMES: literal
        $this->onQueue(QueueNamesList::Slow); // NAMES: slow
        $this->onQueue(queue: QueueNamesList::Slow->value); // NAMES: slow
        $job?->allOnQueue(QueueNames::NAMED); // NAMES: named
        $this->queue = 'assigned'; // NAMES: assigned
        $job->queue = 'outside'; // NAMES: outside
        $job
            ->delay(5)
            ->onQueue('chained'); // NAMES: chained

        $this->onQueue($name); // BAD: a variable
        $this->onQueue('a'.'b'); // BAD: an expression
        $this->onQueue("{$name}"); // BAD: a string with a variable in it
        $this->onQueue(config('queue.name')); // BAD: a setting
        $this->onQueue(self::NAME); // BAD: self, use the class name
        $this->onQueue(QueueNamesList::Missing); // BAD: no such case
        $this->onQueue(...[$name]); // BAD: spread
        $later = $this->onQueue(...); // BAD: taken as a callable
        $this->onQueue(''); // BAD: empty
        $this->queue ??= $name; // BAD: a variable
        $job->onQueue(); // BAD: no name
    }

    public const string NAMED = 'named';

    public function viaQueue(): string
    {
        return 'listener'; // NAMES: listener
    }

    /** @return array<string, string> */
    public function viaQueues(string $name): array
    {
        return [
            'mail' => 'mails', // NAMES: mails
            'push' => $name, // BAD: a variable
        ];
    }

    public function facades(Schedule $schedule, object $job, string $name): void
    {
        Queue::push($job, '', 'pushed'); // NAMES: pushed
        Queue::pushOn('pushed-on', $job); // NAMES: pushed-on
        Queue::later(5, $job, queue: 'later'); // NAMES: later
        Queue::laterOn('later-on', 5, $job); // NAMES: later-on
        Queue::bulk([$job], '', $name); // BAD: a variable
        Queue::route(self::class, 'routed'); // BAD: a route is not followed
        Queue::connection('redis')->push($job); // BAD: another connection
        Mail::queue($job, 'mail-queue'); // NAMES: mail-queue
        Nightly::job($job, 'scheduled')->daily(); // NAMES: scheduled
        $schedule->job($job, $name)->daily(); // BAD: a variable
    }

    public function notNamed(Schedule $schedule, object $job): void
    {
        Queue::push($job);
        Mail::queue($job);
        Nightly::job($job)->daily();
        $schedule->job($job, null, 'redis')->daily();
        // $this->onQueue('comment'), or in a string: "onQueue('text')".
        collect([])->push($job, '', 'not a queue');
        $queue = 'a local variable';
    }
}

/** A job may let its caller choose: then no reader of the source can know the name. */
final class QueueNamesPromoted implements ShouldQueue
{
    public function __construct(public string $queue = 'default') {} // BAD: the caller chooses
}

/** Not a queued class: `queue` is also the instant GP queue, and is left alone. */
final class QueueNamesPlain
{
    public string $queue = 'waiting room';

    public function __construct(string $name)
    {
        $this->queue = $name;
    }
}
