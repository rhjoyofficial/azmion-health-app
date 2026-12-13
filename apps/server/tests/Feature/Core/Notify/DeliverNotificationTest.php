<?php

declare(strict_types=1);

use App\Core\Notify\Channels\LogChannel;
use App\Core\Notify\DeliverNotification;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\RenderedMessage;
use App\Core\Time\TestClock;
use App\Models\User;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Core\Notify\NotifyFixtures as F;

/*
 * DeliverNotification + channels (spec/01 section 7 SendNotificationJob, plan-WP-02 decision 6).
 * The test queue is `sync` and the mailer `array`, so these tests see what really went out.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    F::seedSettings();
    F::bookingTemplates();
    $this->user = User::factory()->create(['email' => 'karim@example.test']);
    Log::spy();
});

/** @return list<SentMessage> */
function sentMail(): array
{
    /** @var Mailer $mailer */
    $mailer = app('mailer');

    return $mailer->getSymfonyTransport()->messages()->all();
}

function notifyBooking(User $user): Notification
{
    return app(Notifier::class)->notify($user, F::KEY, F::bookingValues(), locale: 'en');
}

/** @return array<string, DeliverNotification> keyed by channel */
function queuedDeliveries(): array
{
    return Queue::pushed(DeliverNotification::class)->keyBy(fn (DeliverNotification $j): string => $j->channel->value)->all();
}

it('delivers every channel after the commit and records each one', function (): void {
    $n = notifyBooking($this->user);

    $row = Notification::query()->sole();
    expect($row->delivered_channels)->toBe([NotifyChannel::InApp, NotifyChannel::Push, NotifyChannel::Sms, NotifyChannel::Email])
        ->and($row->push_status)->toBe('sent');

    $mail = sentMail();
    expect($mail)->toHaveCount(1);
    $email = $mail[0]->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe('karim@example.test')
        ->and($email->getSubject())->toBe('Your booking is confirmed')
        ->and($email->getTextBody())->toBe("Dear patient,\nyour consult with Dr. Rahman is confirmed for 15/01/2027 12:00.")
        ->and($email->getHtmlBody())->toBeNull();

    Log::shouldHaveReceived('info')->with('notify.sms', Mockery::on(fn (array $c): bool => $c['notification_id'] === $n->id
        && $c['body'] === 'বুকিং নিশ্চিত: 15/01/2027 12:00' && $c['locale'] === 'bn'))->once();
    Log::shouldHaveReceived('info')->with('notify.push', Mockery::on(fn (array $c): bool => $c['body'] === 'Booking confirmed for 15/01/2027 12:00.'))->once();
    Log::shouldHaveReceived('info')->with('notify.email', Mockery::any())->once();
});

it('delivers once even when the same job runs twice', function (): void {
    Queue::fake();
    $n = notifyBooking($this->user);
    $jobs = queuedDeliveries();

    foreach (['email', 'sms', 'push', 'in_app', 'email', 'sms', 'push', 'in_app'] as $channel) {
        app()->call([$jobs[$channel], 'handle']);
    }

    expect(sentMail())->toHaveCount(1)
        ->and(Notification::query()->sole()->delivered_channels)->toBe([NotifyChannel::Email, NotifyChannel::Sms, NotifyChannel::Push, NotifyChannel::InApp])
        ->and(Notification::query()->sole()->push_status)->toBe('sent');
    Log::shouldHaveReceived('info')->with('notify.sms', Mockery::any())->once();
    Log::shouldHaveReceived('info')->with('notify.push', Mockery::any())->once();
});

it('sends nothing when the transaction around the notify call rolls back', function (): void {
    try {
        DB::transaction(function (): void {
            notifyBooking($this->user);
            throw new RuntimeException('the booking failed after the notify call');
        });
    } catch (RuntimeException) {
    }

    expect(Notification::query()->count())->toBe(0)
        ->and(sentMail())->toBe([]);
    Log::shouldNotHaveReceived('info');
});

it('records a channel as skipped when there is nobody to send to', function (): void {
    Queue::fake();
    notifyBooking($this->user);
    $jobs = queuedDeliveries();
    $this->user->delete();

    app()->call([$jobs['push'], 'handle']);
    app()->call([$jobs['email'], 'handle']);

    $row = Notification::query()->sole();
    expect($row->push_status)->toBe('skipped')
        ->and($row->delivered_channels)->toBe([NotifyChannel::Push, NotifyChannel::Email])
        ->and(sentMail())->toBe([]);
    Log::shouldHaveReceived('info')->with('notify.push.skipped', Mockery::on(fn (array $c): bool => $c['reason'] === 'no such user'))->once();
});

it('marks push failed when its retries are used up, and only push', function (): void {
    Queue::fake();
    notifyBooking($this->user);
    $jobs = queuedDeliveries();

    $jobs['email']->failed(new RuntimeException('smtp down'));
    expect(Notification::query()->sole()->push_status)->toBe('queued');

    $jobs['push']->failed(new RuntimeException('fcm down'));
    expect(Notification::query()->sole()->push_status)->toBe('failed')
        ->and(Notification::query()->sole()->delivered_channels)->toBe([]);
});

it('refuses a channel the notification was not sent on, and exits when the row is gone', function (): void {
    Queue::fake();
    $n = app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), channels: []);
    $createdAt = $n->created_at->format(Notification::TIME_FORMAT);
    $message = new RenderedMessage('en', 1, null, 'text');

    expect(fn () => app()->call([new DeliverNotification($n->id, $createdAt, NotifyChannel::Sms, $message), 'handle']))
        ->toThrow(LogicException::class, 'was not asked to go by sms');

    app()->call([new DeliverNotification('01a26990-0000-7000-8000-00000000dead', $createdAt, NotifyChannel::Sms, $message), 'handle']);
    Log::shouldNotHaveReceived('info');
});

it('keeps the message text encrypted on the queue', function (): void {
    config(['queue.default' => 'database']);

    notifyBooking($this->user);

    $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
    expect(DB::table('jobs')->count())->toBe(4)
        ->and($payloads)->not->toContain('Rahman')
        ->and($payloads)->not->toContain('15/01/2027');
});

it('keeps message text out of the log outside local and testing', function (): void {
    Queue::fake();
    $n = notifyBooking($this->user);
    app()->detectEnvironment(fn (): string => 'production');

    $body = 'বুকিং নিশ্চিত: Dr. Rahman';
    app(LogChannel::class)->deliver($n, NotifyChannel::Sms, new RenderedMessage('bn', 1, null, $body));

    Log::shouldHaveReceived('info')->with('notify.sms', Mockery::on(fn (array $c): bool => ! array_key_exists('body', $c)
        && ! array_key_exists('title', $c) && $c['body_length'] === mb_strlen($body)))->once();
});
