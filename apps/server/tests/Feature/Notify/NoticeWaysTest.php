<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Core\Notify\NotifyFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;

/*
 * The Notifier writes the notice and the rows of its SMS and mail in one transaction (plan-WP-15 decisions 1, 3 and 10); which of
 * them there are is decided by NoticeRules and `notifications.sms_by_notice`, not by the caller.
 */

beforeEach(function (): void {
    $this->clock = MessageFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    $this->user = MessageFixtures::login();
    DB::table('users')->where('id', $this->user->id)->update(['email' => 'karim@example.test']);
    $this->user->refresh();
    $this->person = NotifyFixtures::personOf($this->user);
    $this->booking = (string) Str::uuid7();
    // The booking of these tests is only an id; who may see a real one: tests/Feature/Booking/BookingTextsTest.php.
    app(AskAgain::class)->shownTo('booking', fn (): MayStillHear => new class implements MayStillHear
    {
        public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
        {
            return true;
        }
    });
    $this->isTrue = $isTrue = new ArrayObject(['yes' => true]);
    app(AskAgain::class)->about('booking', fn (): StillTrue => new class($isTrue) implements StillTrue
    {
        public function __construct(private readonly ArrayObject $isTrue) {}

        public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
        {
            return $this->isTrue['yes'];
        }
    });
});

/** @param  array<string, mixed>  $more */
function wayNotify(string $key = 'booking.confirmed', array $more = []): ?Notification
{
    $values = ['doctor' => 'Dr. Rahman', 'date' => '16/01/2027', 'time' => '18:00', 'minutes' => 10];

    return app(Notifier::class)->notify(...['user' => test()->user, 'templateKey' => $key, 'values' => $values, 'locale' => 'en', 'personId' => test()->person, 'about' => new MessageAbout('booking', test()->booking), ...$more]);
}

/** @return list<string> "channel state reason" of every row, in the order they were written */
function wayRows(): array
{
    return MessageLog::query()->orderBy('id')->get()->map(fn (MessageLog $row): string => trim("{$row->channel} {$row->status} {$row->reason}"))->all();
}

it('writes the notice and its SMS together, and sends the SMS after the commit', function (): void {
    $start = CarbonImmutable::parse('2027-01-16 12:00:00');
    $notice = DB::transaction(function () use ($start): ?Notification {
        $notice = wayNotify(more: ['validUntil' => $start]);
        expect(wayRows())->toBe(['sms queued'])->and($this->sms->handed)->toBe([]);

        return $notice;
    });

    $row = MessageLog::query()->sole();
    expect($row)->status->toBe('sent')->pot->toBe('normal')->circle->toBe('side')->person_id->toBe($this->person)->user_id->toBe($this->user->id)
        ->notification_id->toBe($notice?->id)->about_type->toBe('booking')->about_id->toBe($this->booking)->must_arrive->toBeFalse()
        ->and($row->valid_until?->equalTo($start))->toBeTrue()
        ->and($notice?->channels)->toBe([NotifyChannel::InApp, NotifyChannel::Sms])
        ->and($notice?->delivered_channels)->toBe([NotifyChannel::InApp])
        ->and($this->sms->handed)->toHaveCount(1)
        // Our name in the language of the text, and nothing that leads to an illness.
        ->and($this->sms->handed[0]->body)->toStartWith('Dorodi: ')->toContain('16/01/2027')->toContain('18:00')->not->toContain('Rahman');
});

it('leaves nothing behind when the change around it is rolled back', function (): void {
    try {
        DB::transaction(function (): void {
            wayNotify();
            throw new RuntimeException('the booking failed');
        });
    } catch (RuntimeException) {
    }

    expect(Notification::query()->count())->toBe(0)->and(wayRows())->toBe([])->and($this->sms->handed)->toBe([]);
});

it('tells one event once, also when it is told twice; another start is another event', function (): void {
    $once = fn (string $start): array => ['once' => "booking.confirmed:{$this->booking}:{$start}:{$this->user->id}"];

    expect(wayNotify(more: $once('18:00')))->not->toBeNull()
        ->and(wayNotify(more: $once('18:00')))->toBeNull()
        ->and(wayNotify(more: $once('19:00')))->not->toBeNull()
        ->and(Notification::query()->count())->toBe(2)->and($this->sms->handed)->toHaveCount(2)
        // One key for each way, so an SMS that comes later is not swallowed by its own notice.
        ->and(DB::table('notice_keys')->count())->toBe(4);
});

it('sends the SMS again when it had ended as not true any more, without a second notice in the app', function (): void {
    $more = ['once' => "booking.reminder_hour:{$this->booking}:18:00:60:{$this->user->id}"];
    $this->isTrue['yes'] = false;
    wayNotify('booking.reminder_hour', $more);
    expect(wayRows())->toBe(['sms skipped not_true_any_more']);

    $this->isTrue['yes'] = true;
    expect(wayNotify('booking.reminder_hour', $more))->toBeNull();

    expect($this->sms->handed)->toHaveCount(1)->and(Notification::query()->count())->toBe(1);
});

it('holds only the SMS until the time it is given, and its job starts at that second', function (): void {
    Queue::fake();
    wayNotify(more: ['notBefore' => $this->clock->now()->addSeconds(30)]);

    expect(Notification::query()->sole()->delivered_channels)->toBe([NotifyChannel::InApp])
        ->and(MessageLog::query()->sole()->due_at?->equalTo($this->clock->now()->addSeconds(30)))->toBeTrue();
    Queue::assertPushed(SendMessage::class, fn (SendMessage $job): bool => $job->delay === 30);
});

it('asks for the circle of the person it is about, and says who must get it in any case', function (): void {
    $person = (string) Str::uuid7();
    Queue::fakeFor(fn () => wayNotify('booking.moved', ['personId' => $person]));

    expect(MessageLog::query()->sole())->circle->toBe('side')->person_id->toBe($person)->must_arrive->toBeTrue();
});

it('writes no SMS for a login that the caller leaves out, for a key without a rule, and when the setting says no', function (): void {
    wayNotify(more: ['withSms' => false]);
    NotifyFixtures::template('in_app', 'en', 'News.', 'News', key: 'test.no_rule');
    NotifyFixtures::template('sms', 'en', 'News.', key: 'test.no_rule');
    wayNotify('test.no_rule', ['personId' => null]);
    MessageFixtures::setting('notifications.sms_by_notice', ['booking_confirmed' => false]);
    wayNotify();

    expect(wayRows())->toBe([])->and(Notification::query()->count())->toBe(3)
        ->and(Notification::query()->latest('id')->first()?->channels)->toBe([NotifyChannel::InApp]);
});

it('needs no phone: the notice in the app stands, the SMS says why it did not go', function (): void {
    $this->user = User::factory()->create()->refresh();
    wayNotify(more: ['personId' => NotifyFixtures::personOf($this->user)]);

    expect(wayRows())->toBe(['sms skipped no_number'])->and(Notification::query()->count())->toBe(1);
});

describe('mail', function (): void {
    beforeEach(function (): void {
        NotifyFixtures::template('in_app', 'en', 'You are invited.', 'Invitation', key: 'staff.test_mail');
        NotifyFixtures::template('email', 'en', "Open {{link}}.\nIt is open for a day.", 'Invitation to {{brand}}', key: 'staff.test_mail');
        $this->mail = fn () => wayNotify('staff.test_mail', ['values' => ['link' => 'https://example.test/a'], 'personId' => null, 'about' => null]);
    });

    it('is a row too, goes to the address of the login, and takes nothing from the pots of the SMS', function (): void {
        ($this->mail)();

        $row = MessageLog::query()->sole();
        $sent = app('mailer')->getSymfonyTransport()->messages()->all();
        expect($row)->channel->toBe('email')->status->toBe('logged')->provider->toBe('log_only')->parts->toBeNull()->to_masked->toBe('k***@***.test')
            ->and($sent)->toHaveCount(1)
            ->and($sent[0]->getOriginalMessage()->getSubject())->toBe('Invitation to Dorodi')
            ->and($sent[0]->getOriginalMessage()->getTextBody())->toBe("Open https://example.test/a.\nIt is open for a day.")
            ->and($sent[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('karim@example.test')
            ->and(DB::table('sms_day_pots')->count())->toBe(0)
            ->and((string) DB::table('message_logs')->value('body_enc'))->not->toContain('example.test');
    });

    it('is never held at night, and does not count for the SMS of a person', function (): void {
        MessageFixtures::setting('sms.per_person', ['normal_hour' => 1, 'normal_day' => 1, 'urgent_hour' => 1]);
        $this->clock->set('2027-01-15 20:00:00');
        ($this->mail)();
        ($this->mail)();
        $this->clock->set('2027-01-16 06:00:00');
        wayNotify();

        expect(wayRows())->toBe(['email logged', 'email logged', 'sms sent']);
    });

    it('ends as "no service" where nobody has chosen one, and says never "sent"', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        ($this->mail)();

        expect(wayRows())->toBe(['email skipped no_service'])->and(app('mailer')->getSymfonyTransport()->messages()->all())->toBe([]);
    });

    it('does not go to a login without an address, nor about sample data to a service', function (): void {
        DB::table('users')->where('id', $this->user->id)->update(['email' => '']);
        ($this->mail)();

        expect(wayRows())->toBe(['email skipped no_address']);
    });

    it('is tried again when it could not be handed over', function (): void {
        app('mailer')->alwaysFrom('not an address');
        ($this->mail)();

        expect(MessageLog::query()->sole())->status->toBe('waiting')->attempts->toBe(1);
    });
});

it('has no push before the phone app: the notice says so and no row is written', function (): void {
    NotifyFixtures::template('in_app', 'en', 'News.', 'News', key: 'security.test_push');
    NotifyFixtures::template('push', 'en', 'News.', 'News', key: 'security.test_push');
    wayNotify('security.test_push', ['personId' => null, 'about' => null]);

    expect(Notification::query()->sole())->push_status->toBe('skipped')->delivered_channels->toBe([NotifyChannel::InApp])->and(wayRows())->toBe([]);
});
