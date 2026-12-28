<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Notify\Sms\SmsMessage;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * plan-WP-15, the peak: 5,000 reminders for one minute and a service that takes 20 a second. Nobody is left out and nobody gets two,
 * with our own brake and without it, a code of the same minutes does not stand behind them, and the last message costs the database no
 * more than the first. The seconds are those of the test clock: three workers, a tenth of a second for each call of the service, a
 * hundredth for a job that only waits: 300 hundredths of work in a second. How the reminders come to be (from the bookings, once each) is asked by the group that builds them.
 *
 * Every run takes a tenth of all of it: 500 reminders, a service of 2 a second and 30 hundredths of work in a second, so the line is as
 * long in seconds as the whole one. The whole one takes many minutes and runs by hand, alone:
 * DORODI_PEAK_MESSAGES=5000 php artisan test tests/Feature/Notify/Load
 */

const PEAK_OF_EVERY_RUN = 500;
const PEAK_MESSAGES_FOR_EACH_A_SECOND = 250;
const PEAK_WHOLE = 5000;
const PEAK_HUNDREDTHS_A_SECOND = 300;

function peakMessages(): int
{
    return (int) (getenv('DORODI_PEAK_MESSAGES') ?: PEAK_OF_EVERY_RUN);
}

function peakServiceASecond(): int
{
    return intdiv(peakMessages(), PEAK_MESSAGES_FOR_EACH_A_SECOND);
}

/**
 * The middle number of the first fifth and of the last fifth of the list.
 *
 * @param  list<int>  $statements
 * @return array{first: int, last: int}
 */
function peakFirstAndLast(array $statements): array
{
    $fifth = max(1, intdiv(count($statements), 5));
    $middle = function (array $some): int {
        sort($some);

        return $some[intdiv(count($some), 2)];
    };

    return ['first' => $middle(array_slice($statements, 0, $fifth)), 'last' => $middle(array_slice($statements, -$fifth))];
}

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    // The test runs inside one transaction, and Laravel never releases the savepoint of an inner commit: thousands of open ones
    // make every statement slower. In the program these are real commits.
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
        $level = $event->connection->transactionLevel();
        if ($level >= 1) {
            $event->connection->getPdo()->exec('RELEASE SAVEPOINT trans'.($level + 1));
        }
    });
    Queue::fake();
    MessageFixtures::parts(['normal' => 2 * peakMessages()]);
    $this->sms = FakeSmsGateway::bind();
    $this->asked = [];
    $this->taken = [];
    $this->sms->says(function (SmsMessage $message): SmsAnswer {
        $second = now()->getTimestamp();
        $this->asked[$second] = ($this->asked[$second] ?? 0) + 1;
        if ($this->asked[$second] > peakServiceASecond()) {
            return SmsAnswer::later();
        }
        $this->taken[$message->to] = ($this->taken[$message->to] ?? 0) + 1;

        return SmsAnswer::accepted('ref');
    });
});

it('gets every reminder of one minute out once, and no code waits behind them', function (bool $withBrake): void {
    $messages = peakMessages();
    $brake = $withBrake ? peakServiceASecond() : 0;
    MessageFixtures::setting('sms.per_second', $brake);
    $end = $this->clock->now()->addHour();
    $statements = 0;
    DB::listen(function () use (&$statements): void {
        $statements++;
    });
    [$numbers, $toWrite, $toSend] = [[], [], []];
    DB::transaction(function () use ($end, $messages, &$statements, &$numbers, &$toWrite): void {
        for ($i = 0; $i < $messages; $i++) {
            $before = $statements;
            $numbers[] = $number = '+88017'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            app(Outbox::class)->sms(OutgoingSms::toNumber($number, 'test.message', 'Your consult begins in one hour.', Pot::Normal,
                about: MessageFixtures::thing(), validUntil: $end));
            $toWrite[] = $statements - $before;
        }
    });

    $began = hrtime(true);
    [$seen, $ran, $later, $ready, $fifths] = [0, 0, [], [], []];
    for ($second = 0; $second < 3600 && MessageLog::query()->whereIn('status', ['queued', 'waiting'])->exists(); $second++) {
        if ($second > 0 && $second % 60 === 0) {
            Artisan::call('messages:run');
        }
        if ($second === 30) {
            $code = MessageFixtures::rowOnly(OutgoingSms::toNumber('+8801811000001', 'test.message', 'A code.', Pot::CodeNew, about: MessageFixtures::thing()));
            // The workers of the codes are their own; `sync` would only write the job down here.
            app()->call([new SendMessage($code), 'handle']);
            expect(MessageFixtures::row($code)->status)->toBe('sent');
        }
        $jobs = Queue::pushedJobs()[SendMessage::class] ?? [];
        for (; $seen < count($jobs); $seen++) {
            $later[$second + (int) $jobs[$seen]['job']->delay][] = $jobs[$seen]['job'];
        }
        array_push($ready, ...($later[$second] ?? []));
        unset($later[$second]);
        for ($hundredths = intdiv(PEAK_HUNDREDTHS_A_SECOND * $messages, PEAK_WHOLE); $hundredths > 0 && $ready !== [];) {
            [$calls, $got, $before] = [count($this->sms->handed), count($this->taken), $statements];
            app()->call([array_shift($ready), 'handle']);
            $ran++;
            if (count($this->taken) > $got) {
                $toSend[] = $statements - $before;
                if (count($toSend) % intdiv($messages, 5) === 0) {
                    $fifths[] = sprintf('%.1f s (%d jobs)', (hrtime(true) - $began) / 1e9, $ran);
                }
            }
            $hundredths -= count($this->sms->handed) > $calls ? 10 : 1;
        }
        $this->clock->advance('PT1S');
    }

    $states = MessageLog::query()->where('pot', 'normal')->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status')->all();
    [$write, $send] = [peakFirstAndLast($toWrite), peakFirstAndLast($toSend)];
    fwrite(STDERR, sprintf("\nSIZE %d reminders, service %d a second, brake %d: the last one left after %d s of the test clock, %d calls of the service, at most %d in one second, %d jobs; statements to write one %d (last %d), to send one %d (last %d); the program itself took %.1f ms for each; each fifth sent after %s\n",
        $messages, peakServiceASecond(), $brake, $second, count($this->sms->handed), max($this->asked), $seen, $write['first'], $write['last'], $send['first'], $send['last'], (hrtime(true) - $began) / 1e6 / $messages, implode(', ', $fifths)));

    // Nobody is left out.
    expect($states)->toBe(['sent' => $messages])
        ->and(array_diff($numbers, array_keys($this->taken)))->toBe([])
        // Nobody gets two.
        ->and(max($this->taken))->toBe(1)
        // With the brake the service is never asked for more than it takes; without it, it has to say "later".
        ->and(max($this->asked) <= peakServiceASecond())->toBe($withBrake)
        ->and(count($this->sms->handed) - 1 === $messages)->toBe($withBrake)
        ->and($second)->toBeLessThan(900)
        // The last one costs no more statements than the first; one that the service sent back has paid its pot already and costs less.
        ->and($write['last'])->toBeLessThanOrEqual($write['first'])
        ->and($send['last'])->toBeLessThanOrEqual($send['first']);
})->with(['with our brake' => true, 'without it' => false]);
