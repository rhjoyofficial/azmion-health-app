<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Notify\Contracts\ReminderSource;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\PlannedReminders;
use App\Core\Notify\ReminderSources;
use App\Core\Notify\SnoozeReminder;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Support\Reminders\BookingReminders;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RacePair;

/*
 * The races of the reminders (plan-WP-15 decisions 12, 15 and 40), two connections that commit: two clocks, a reminder against a move and
 * a cancel, and a message written into a month that is just leaving.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
    [$this->user, $this->booking, $this->other] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();

        return [$user, MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot($doctor, '2027-01-18 09:00')), BookingFixtures::slot($doctor, '2027-01-19 09:00')];
    });
    // A day before: nine o'clock in Dhaka.
    $this->clock->set('2027-01-17 03:00:00');
    $this->version = $this->pair->on(fn (): string => MyBookingFixtures::version($this->booking->id));
    $this->told = fn (): int => $this->pair->on(fn (): int => Notification::query()->where('user_id', $this->user->id)->where('template_key', 'like', 'booking.reminder%')->count());
});

afterEach(function (): void {
    // A table without an id of its own, which down() does not find.
    $this->pair->committed(fn () => DB::table('notice_keys')->where('key', 'like', 'booking.%')->orWhere('key', 'like', 'doctor.%')->delete());
    $this->pair->down();
});

function wp15aRemind(int $mark = 1440): string
{
    app()->forgetScopedInstances();
    app(BookingReminders::class)->tell($mark, [test()->booking->id]);

    return 'done';
}

it('two clocks at one moment: everybody hears it once, and one SMS is written', function (string $level): void {
    // The hour before: as the settings come, that is the one with an SMS.
    $this->clock->set('2027-01-18 02:00:00');
    $remind = fn (): string => wp15aRemind(60);
    $answer = $this->pair->raceThenAgain($level, $remind, $remind);

    expect($answer)->toBe(['waited' => true, 'value' => 'done', 'error' => null])->and(($this->told)())->toBe(1)
        ->and($this->pair->on(fn (): int => MessageLog::query()->where('user_id', $this->user->id)->where('template_key', 'booking.reminder_hour')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('a reminder and a change of the booking at one moment: told before it, or not at all', function (string $level, string $change, bool $isReminderFirst): void {
    $changed = function () use ($change): string {
        app()->forgetScopedInstances();

        return $change === 'moved'
            ? app(MoveBooking::class)->handle($this->user, $this->booking->person_id, $this->booking->id, $this->other, $this->version)->status
            : app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($this->user, true, null, 'asked by phone', $this->version))->status;
    };
    $remind = fn (): string => wp15aRemind();
    $answer = $isReminderFirst ? $this->pair->raceThenAgain($level, $remind, $changed) : $this->pair->raceThenAgain($level, $changed, $remind);

    expect($answer)->toBe(['waited' => true, 'value' => $isReminderFirst ? ($change === 'moved' ? 'confirmed' : 'cancelled') : 'done', 'error' => null])
        ->and(($this->told)())->toBe($isReminderFirst ? 1 : 0);
})->with(RacePair::LEVELS)->with(['moved', 'cancelled'])->with(['the reminder first' => true, 'the change first' => false]);

function wp15aPlanned(RacePair $pair, string $status = 'pending'): ScheduledNotification
{
    app(ReminderSources::class)->bind('test_medicine', fn (): ReminderSource => new class implements ReminderSource
    {
        public function stillWanted(string $refId, string $userId): bool
        {
            return true;
        }

        public function values(string $refId, string $userId): array
        {
            return ['date' => '17/01/2027', 'from' => '09:00', 'to' => '10:00'];
        }

        public function link(string $refId, string $userId): ?NotificationLink
        {
            return null;
        }
    });

    return $pair->committed(fn (): ScheduledNotification => ScheduledNotification::factory()->create(['user_id' => test()->user->id, 'template_key' => 'doctor.shift_published',
        'ref_type' => 'test_medicine', 'fire_at' => now(), 'status' => $status]));
}

it('two workers with one planned reminder: the second passes over it and does not wait', function (string $level): void {
    $row = wp15aPlanned($this->pair);
    $tell = function () use ($row): string {
        app(PlannedReminders::class)->tell([$row->id]);

        return 'done';
    };
    $answer = $this->pair->raceThenAgain($level, $tell, $tell);

    expect($answer)->toBe(['waited' => false, 'value' => 'done', 'error' => null])
        ->and($this->pair->on(fn (): string => $row->refresh()->status))->toBe('sent')
        ->and($this->pair->on(fn (): int => Notification::query()->where('user_id', $this->user->id)->where('template_key', 'doctor.shift_published')->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('"remind me again" pressed twice at one moment: one new reminder', function (string $level): void {
    $row = wp15aPlanned($this->pair, 'sent');
    $press = fn (): ?string => app(SnoozeReminder::class)->handle(User::query()->findOrFail($this->user->id), $row->id)?->id;
    $answer = $this->pair->raceThenAgain($level, $press, $press);
    $next = $this->pair->on(fn (): array => ScheduledNotification::query()->where('snoozed_from_id', $row->id)->pluck('id')->all());

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($next)->toBe([$answer['value']]);
})->with(RacePair::LEVELS);

it('a row written into a month that is just leaving: the month stays with its row', function (): void {
    $this->pair->committed(fn () => app(Partitions::class)->ensure('message_logs', CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-01')));
    $write = fn (): string => MessageLog::factory()->create(['user_id' => $this->user->id, 'created_at' => CarbonImmutable::parse('2026-11-05 00:00:00+00')])->id;
    $drop = fn (): array => app(Partitions::class)->dropEmptyBefore('message_logs', CarbonImmutable::parse('2026-12-01 00:00:00+00'));
    $answer = $this->pair->race('READ COMMITTED', $write, $drop);

    expect($answer)->toBe(['waited' => true, 'value' => [], 'error' => null])
        ->and($this->pair->on(fn (): int => MessageLog::query()->where('created_at', '<', CarbonImmutable::parse('2026-12-01 00:00:00+00'))->count()))->toBe(1);
    $this->pair->committed(fn () => DB::table('message_logs')->where('created_at', '<', '2026-12-01 00:00:00+00')->delete());

    expect($this->pair->committed($drop))->toBe(['message_logs_2026_11']);
});
