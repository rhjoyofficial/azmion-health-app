<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Notify\DeliverNotification;
use App\Core\Notify\MissingPlaceholder;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateNotFound;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Core\Notify\NotifyFixtures as F;
use Tests\Support\FactorsFixtures;

/*
 * Notifier (spec/01 6.1, spec/02 section 10, FR-NTF-01..03): render, write the row, queue one job per channel.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00.123456');
    F::seedSettings();
    F::bookingTemplates();
    $this->user = User::factory()->create();
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    Queue::fake();
});

/** @return list<DeliverNotification> */
function pushedDeliveries(): array
{
    return Queue::pushed(DeliverNotification::class)->values()->all();
}

it('writes the row and queues exactly one delivery job per channel', function (): void {
    $bookingId = '01a26990-0000-7000-8000-0000000000b1';

    $n = app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), link: new NotificationLink('booking', $bookingId), locale: 'en');

    $row = Notification::query()->sole();
    expect($row->id)->toBe($n->id)
        ->and($row->user_id)->toBe($this->user->id)
        ->and($row->created_at->format('Y-m-d H:i:s.u'))->toBe('2027-01-15 06:00:00.123456')
        ->and($row->template_key)->toBe('booking.confirmed')
        ->and($row->template_version)->toBe(3)
        ->and($row->channels)->toBe([NotifyChannel::InApp, NotifyChannel::Push, NotifyChannel::Sms, NotifyChannel::Email])
        ->and($row->delivered_channels)->toBe([])
        ->and($row->title)->toBe('Booking confirmed')
        ->and($row->body_enc)->toBe('Your consult with Dr. Rahman is confirmed for 15/01/2027 12:00. Serial 12.')
        ->and($row->data)->toEqual(['type' => 'booking', 'id' => $bookingId])
        ->and($row->push_status)->toBe('queued')
        ->and($row->read_at)->toBeNull();

    $raw = DB::table('notifications')->where('id', $n->id)->value('body_enc');
    expect($raw)->not->toContain('Rahman');

    $jobs = pushedDeliveries();
    expect($jobs)->toHaveCount(4)
        ->and(array_map(fn (DeliverNotification $j): string => $j->channel->value, $jobs))->toBe(['in_app', 'push', 'sms', 'email'])
        ->and(array_unique(array_map(fn (DeliverNotification $j): string => $j->notificationId, $jobs)))->toBe([$n->id])
        ->and($jobs[0]->message)->toBeNull()
        ->and($jobs[1]->message?->body)->toBe('Booking confirmed for 15/01/2027 12:00.')
        ->and($jobs[3]->message?->title)->toBe('Your booking is confirmed');
    Queue::assertPushedOn('default', DeliverNotification::class);
});

it('sends only the channels asked for, always with in_app, and stores no push status without push', function (): void {
    app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), locale: 'en', channels: [NotifyChannel::Email]);

    $row = Notification::query()->sole();
    expect($row->channels)->toBe([NotifyChannel::InApp, NotifyChannel::Email])
        ->and($row->push_status)->toBeNull()
        ->and($row->data)->toBe([])
        ->and(DB::table('notifications')->value('data'))->toBe('{}')
        ->and(array_map(fn (DeliverNotification $j): string => $j->channel->value, pushedDeliveries()))->toBe(['in_app', 'email']);
});

it('falls back to the other language per channel and pins the in_app version it used', function (): void {
    // No locale given and no users.locale yet: Bangla (DR-22). Push and email exist only in English.
    app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues());

    $row = Notification::query()->sole();
    $byChannel = collect(pushedDeliveries())->keyBy(fn (DeliverNotification $j): string => $j->channel->value);

    expect($row->title)->toBe('বুকিং নিশ্চিত')
        ->and($row->body_enc)->toBe('Dr. Rahman এর সাথে আপনার পরামর্শ 15/01/2027 12:00 সময়ে নিশ্চিত। সিরিয়াল 12।')
        ->and($row->template_version)->toBe(2)
        ->and($byChannel['sms']->message?->locale)->toBe('bn')
        ->and($byChannel['push']->message?->locale)->toBe('en')
        ->and($byChannel['email']->message?->locale)->toBe('en');
});

it('writes whole numbers in Bangla digits when lang.digits says so', function (): void {
    $this->actingAs($this->user);
    app(SettingsService::class)->set('lang.digits', 'bangla', SettingScope::global(), 'Bangla digits for the pilot');

    app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), channels: []);

    // The serial is a number (digit style applies); the date is text the caller already formatted.
    expect(Notification::query()->sole()->body_enc)->toEndWith('15/01/2027 12:00 সময়ে নিশ্চিত। সিরিয়াল ১২।');
});

it('refuses a missing placeholder before anything is written or queued', function (): void {
    $values = F::bookingValues();
    unset($values['doctor_name']);

    expect(fn () => app(Notifier::class)->notify($this->user, F::KEY, $values, locale: 'en'))
        ->toThrow(MissingPlaceholder::class, 'doctor_name');
    expect(Notification::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses a key or channel without a published template, and a language it does not know', function (): void {
    F::template('in_app', 'en', 'Draft only', key: 'rx.signed', status: 'draft');
    F::template('in_app', 'en', 'Your prescription is ready.', key: 'rx.ready');
    $notifier = app(Notifier::class);

    expect(fn () => $notifier->notify($this->user, 'rx.signed'))
        ->toThrow(TemplateNotFound::class, 'no published template rx.signed for in_app');
    expect(fn () => $notifier->notify($this->user, 'rx.ready', channels: [NotifyChannel::Push]))
        ->toThrow(TemplateNotFound::class, 'rx.ready for push');
    expect(fn () => $notifier->notify($this->user, F::KEY, F::bookingValues(), locale: 'fr'))
        ->toThrow(InvalidArgumentException::class, 'not a supported language: fr');

    expect(Notification::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('uses the seeded test template on a fresh database', function (): void {
    $this->seed(NotificationTemplateSeeder::class);
    $this->seed(NotificationTemplateSeeder::class);

    app(Notifier::class)->notify($this->user, 'system.test_message', ['name' => 'Karim'], locale: 'en');

    expect(DB::table('notification_templates')->where('key', 'system.test_message')->count())->toBe(2)
        ->and(Notification::query()->sole()->body_enc)->toBe('Karim, this is a test message.');
});

it('puts a notification on either side of a month boundary into its own monthly partition', function (): void {
    app(Partitions::class)->ensure('notifications', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));

    $this->clock->set('2027-01-31 23:59:59.999999');
    app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), channels: []);
    $this->clock->set('2027-02-01 00:00:00');
    app(Notifier::class)->notify($this->user, F::KEY, F::bookingValues(), channels: []);

    $rows = DB::select("SELECT to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS at, tableoid::regclass::text AS part FROM notifications ORDER BY created_at");
    expect(array_map(fn ($r) => [$r->at, $r->part], $rows))->toBe([
        ['2027-01-31 23:59:59.999999', 'notifications_2027_01'],
        ['2027-02-01 00:00:00.000000', 'notifications_2027_02'],
    ]);
});
