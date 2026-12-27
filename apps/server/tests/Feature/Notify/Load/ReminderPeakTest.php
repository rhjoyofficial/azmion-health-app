<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsAnswer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * plan-WP-15, the peak: 5,000 reminders for one minute and a service that takes 20 a second. None is lost and none fails, with our own
 * brake and without it, and a code of the same minutes does not stand behind them. The seconds are those of the test clock: three workers,
 * a tenth of a second for each call of the service, a hundredth for a job that only waits. How the reminders come to be (from the
 * bookings, once each) is asked by the group that builds them.
 *
 * It takes minutes, so it runs by hand:  DORODI_LOAD=1 php artisan test tests/Feature/Notify/Load
 */

const PEAK_MESSAGES = 5000;
const PEAK_SERVICE_A_SECOND = 20;
const PEAK_WORKERS = 3;

beforeEach(function (): void {
    if (getenv('DORODI_LOAD') !== '1') {
        $this->markTestSkipped('takes minutes: run by hand with DORODI_LOAD=1');
    }
    $this->clock = MessageFixtures::boot();
    Queue::fake();
    MessageFixtures::parts(['normal' => 2 * PEAK_MESSAGES]);
    $this->sms = FakeSmsGateway::bind();
    $taken = [];
    $this->sms->says(function () use (&$taken): SmsAnswer {
        $second = now()->getTimestamp();
        $taken[$second] = ($taken[$second] ?? 0) + 1;

        return $taken[$second] > PEAK_SERVICE_A_SECOND ? SmsAnswer::later() : SmsAnswer::accepted('ref');
    });
});

it('gets every reminder of one minute out, and no code waits behind them', function (int $brake): void {
    MessageFixtures::setting('sms.per_second', $brake);
    $end = $this->clock->now()->addHour();
    DB::transaction(function () use ($end): void {
        for ($i = 0; $i < PEAK_MESSAGES; $i++) {
            app(Outbox::class)->sms(OutgoingSms::toNumber('+88017'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'test.message', 'Your consult begins in one hour.', Pot::Normal,
                about: MessageFixtures::thing(), validUntil: $end));
        }
    });

    $began = hrtime(true);
    [$seen, $later, $ready, $calls] = [0, [], [], 0];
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
        for ($hundredths = 100 * PEAK_WORKERS; $hundredths > 0 && $ready !== []; $hundredths -= count($this->sms->handed) > $calls ? 10 : 1) {
            $calls = count($this->sms->handed);
            app()->call([array_shift($ready), 'handle']);
        }
        $this->clock->advance('PT1S');
    }

    $states = MessageLog::query()->where('pot', 'normal')->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status')->all();
    fwrite(STDERR, sprintf("\n%d reminders, brake %d: the last one left after %d s, %d calls of the service, %d jobs; the program itself took %.1f ms for each\n",
        PEAK_MESSAGES, $brake, $second, count($this->sms->handed), $seen, (hrtime(true) - $began) / 1e6 / PEAK_MESSAGES));

    expect($states)->toBe(['sent' => PEAK_MESSAGES])
        // With the brake the service never has to say "later"; one call is the code.
        ->and(count($this->sms->handed) - 1 === PEAK_MESSAGES)->toBe($brake > 0)
        ->and($second)->toBeLessThan(900);
})->with(['with our brake' => PEAK_SERVICE_A_SECOND, 'without it' => 0]);
