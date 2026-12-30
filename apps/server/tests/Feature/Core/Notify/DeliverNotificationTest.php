<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Core\Notify\NotifyFixtures as F;
use Tests\Support\MessageFixtures;

/*
 * What really leaves for one notice (spec/01 section 7 SendNotificationJob, plan-WP-02 decision 6, plan-WP-15). The test queue is
 * `sync` and the mailer `array`.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    F::seedSettings();
    F::bookingTemplates();
    $this->user = User::factory()->create(['email' => 'karim@example.test']);
});

function sentMails(): int
{
    return count(app('mailer')->getSymfonyTransport()->messages()->all());
}

function notifyBooking(User $user): ?Notification
{
    return app(Notifier::class)->notify($user, F::KEY, F::bookingValues(), personId: F::personOf($user), locale: 'en', about: MessageFixtures::thing());
}

it('delivers once even when the same job runs twice', function (): void {
    notifyBooking($this->user);
    foreach (MessageLog::query()->pluck('id') as $id) {
        SendMessage::dispatchSync($id);
        SendMessage::dispatchSync($id);
    }

    expect(sentMails())->toBe(1)->and(MessageLog::query()->where('channel', 'email')->sole()->status)->toBe('logged');
});

it('keeps the message text encrypted in its row and out of the job', function (): void {
    config(['queue.default' => 'database']);
    notifyBooking($this->user);

    $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
    $rows = DB::table('message_logs')->pluck('body_enc')->implode("\n");
    // The SMS, the mail, and the live line that tells the open pages there is something new.
    expect(DB::table('jobs')->count())->toBe(3)
        ->and($payloads.$rows)->not->toContain('Rahman')->not->toContain('15/01/2027');
});

it('never writes the text or the address into the log', function (): void {
    /** @var list<string> $lines */
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    app('mailer')->alwaysFrom('not an address');
    notifyBooking($this->user);

    expect($lines)->not->toBe([])->and(implode("\n", $lines))->not->toContain('Rahman')->not->toContain('karim@');
});
