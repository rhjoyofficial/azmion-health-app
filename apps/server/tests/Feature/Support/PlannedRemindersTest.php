<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Contracts\ReminderSource;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\NothingToAsk;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\PlannedReminders;
use App\Core\Notify\ReminderSources;
use App\Core\Notify\SnoozeReminder;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MessageFixtures;
use Tests\Support\ReminderFixtures;

/*
 * plan-WP-15 decision 15: the clock of every other reminder. Whoever planned a row answers for it when it is due; here a test source
 * stands in the place of the medicines of WP-17. And "remind me again".
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    $this->user = User::factory()->withPhone()->create()->refresh();
    $this->person = Person::factory()->create(['user_id' => $this->user->id, 'created_by' => $this->user->id]);
    // Words that are published already; what they say does not matter here.
    $this->source = new class implements ReminderSource
    {
        public bool $isWanted = true;

        /** @var list<array{string, string}> */
        public array $asked = [];

        /** @var array<string, string|int> */
        public array $values = ['date' => '17/01/2027', 'from' => '09:00', 'to' => '10:00'];

        public function stillWanted(string $refId, string $userId): bool
        {
            $this->asked[] = [$refId, $userId];

            return $this->isWanted;
        }

        public function values(string $refId, string $userId): array
        {
            return $this->values;
        }

        public function link(string $refId, string $userId): ?NotificationLink
        {
            return null;
        }
    };
    app(ReminderSources::class)->bind('test_medicine', fn (): ReminderSource => $this->source);
});

/** @param  array<string, mixed>  $row */
function planned(array $row = []): ScheduledNotification
{
    return ScheduledNotification::factory()->create(['user_id' => test()->user->id, 'person_id' => test()->person->id, 'template_key' => 'doctor.shift_published',
        'ref_type' => 'test_medicine', 'fire_at' => now()->addMinutes(5), ...$row]);
}

function plannedNotices(): int
{
    return Notification::query()->where('user_id', test()->user->id)->count();
}

it('tells a planned reminder in its minute and not before, once, and says so in its row', function (): void {
    $row = planned();
    ReminderFixtures::minute();
    expect(plannedNotices())->toBe(0)->and($row->refresh()->status)->toBe('pending')->and($this->source->asked)->toBe([]);

    $this->clock->advance('5 minutes');
    ReminderFixtures::minute();
    ReminderFixtures::minute();
    $notice = Notification::query()->where('user_id', $this->user->id)->sole();
    expect($row->refresh()->only(['status', 'notification_id']))->toBe(['status' => 'sent', 'notification_id' => $notice->id])
        ->and($notice->person_id)->toBe($this->person->id)->and($this->source->asked)->toBe([[$row->ref_id, $this->user->id]]);
});

it('sends the SMS of a planned reminder when its package says whether it is still true, and not when it forgot to', function (bool $hasAnswer, string $status, ?string $reason): void {
    $sms = FakeSmsGateway::bind();
    // A sample person is written down and never sent.
    $this->person->forceFill(['is_sample' => false])->save();
    $this->source->values = ['doctor' => 'Dr. Calendar', 'date' => '17/01/2027', 'time' => '9:00 am'];
    if ($hasAnswer) {
        app(AskAgain::class)->about('test_medicine', fn (): StillTrue => new NothingToAsk);
    }
    // A text that has an SMS as the settings come.
    $row = planned(['template_key' => ReminderFixtures::HOUR, 'fire_at' => now()]);
    ReminderFixtures::minute();

    expect($row->refresh()->status)->toBe('sent')->and(plannedNotices())->toBe(1)->and($sms->handed)->toHaveCount($hasAnswer ? 1 : 0)
        ->and(MessageLog::query()->where('user_id', $this->user->id)->sole())->status->toBe($status)->reason->toBe($reason)->about_type->toBe('test_medicine')->about_id->toBe($row->ref_id);
})->with(['it says so' => [true, 'sent', null], 'it forgot' => [false, 'skipped', 'nobody_to_ask']]);

it('ends as cancelled what is not wanted any more, and tells nobody', function (Closure $change): void {
    $row = planned();
    $change();
    $this->clock->advance('6 minutes');
    ReminderFixtures::minute();

    expect($row->refresh()->status)->toBe('cancelled')->and(plannedNotices())->toBe(0);
})->with([
    'the source says no' => [fn () => test()->source->isWanted = false],
    'the login is closed' => [fn () => DB::table('users')->where('id', test()->user->id)->update(['status' => 'closed', 'closed_at' => now()])],
    'the person is switched off' => [fn () => DeletionFixtures::off(test()->person, test()->user)],
]);

it('ends what nobody answers for, with one error for the type and not one for each', function (): void {
    Exceptions::fake();
    $rows = [planned(['ref_type' => 'nobody_knows']), planned(['ref_type' => 'nobody_knows']), planned()];
    $this->clock->advance('6 minutes');
    ReminderFixtures::minute();
    ReminderFixtures::minute();

    expect(array_map(fn (ScheduledNotification $row): string => $row->refresh()->status, $rows))->toBe(['failed', 'failed', 'sent']);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (LogicException $fault): bool => str_contains($fault->getMessage(), 'nobody_knows') && ! str_contains($fault->getMessage(), $rows[0]->id));
});

it('makes a standstill good for a day, and does not tell the reminder of yesterday', function (): void {
    [$old, $late] = [planned(['fire_at' => now()->subHours(25)]), planned(['fire_at' => now()->subHours(23)])];
    ReminderFixtures::minute();

    expect($old->refresh()->status)->toBe('failed')->and($late->refresh()->status)->toBe('sent')->and(plannedNotices())->toBe(1);
});

it('ends one whose words are broken with one report, and tells the others', function (): void {
    Exceptions::fake();
    [$broken, $good] = [planned(['template_key' => 'no.such_text', 'fire_at' => now()->subMinutes(2)]), planned(['fire_at' => now()->subMinute()])];
    ReminderFixtures::minute();
    ReminderFixtures::minute();

    expect($broken->refresh()->status)->toBe('failed')->and($good->refresh()->status)->toBe('sent');
    Exceptions::assertReportedCount(1);
});

it('tells a row again after a worker died, once', function (): void {
    $row = planned(['fire_at' => now()]);
    try {
        DB::transaction(function () use ($row): void {
            app(PlannedReminders::class)->tell([$row->id]);
            expect($row->refresh()->status)->toBe('sent');
            throw new RuntimeException('killed before the commit');
        });
    } catch (RuntimeException) {
    }
    expect($row->refresh()->status)->toBe('pending')->and(plannedNotices())->toBe(0);
    ReminderFixtures::minute();
    ReminderFixtures::minute();

    expect($row->refresh()->status)->toBe('sent')->and(plannedNotices())->toBe(1);
});

it('hands out more than one page of them, the statements grow by the page and an index finds them', function (): void {
    $row = planned(['fire_at' => now()->subMinute()]);
    DB::insert("INSERT INTO scheduled_notifications SELECT (jsonb_populate_record(one, jsonb_build_object('id', uuidv7(), 'ref_id', uuidv7()))).* FROM scheduled_notifications one, generate_series(1, 1200) WHERE one.id = ?", [$row->id]);
    Queue::fake();
    $planned = app(PlannedReminders::class);
    $statements = ReminderFixtures::statements(fn () => $planned->handOut());
    $ids = collect(Queue::pushedJobs())->flatten(1)->flatMap(fn (array $pushed): array => $pushed['job']->reminderIds);

    expect($ids->unique())->toHaveCount(1201)->and($ids)->toHaveCount(1201)->and($statements)->toBe(4)
        ->and(IndexPlan::of("SELECT id FROM scheduled_notifications WHERE status = 'pending' AND fire_at <= now() ORDER BY fire_at, id LIMIT 500"))->toContain('scheduled_notifications_pending_fire_index');
});

it('reminds again after the minutes of the setting, and a second press is the same reminder', function (int $minutes): void {
    MessageFixtures::setting('reminders.snooze_minutes', $minutes);
    $row = planned(['fire_at' => now()]);
    ReminderFixtures::minute();
    $snooze = app(SnoozeReminder::class);
    $next = $snooze->handle($this->user, $row->id);

    expect($next->only(['status', 'snooze_count', 'snoozed_from_id', 'person_id', 'ref_id']))->toBe(['status' => 'pending', 'snooze_count' => 1, 'snoozed_from_id' => $row->id, 'person_id' => $this->person->id, 'ref_id' => $row->ref_id])
        ->and($next->fire_at->equalTo(now()->addMinutes($minutes)))->toBeTrue()
        ->and($row->refresh()->status)->toBe('snoozed')
        ->and($snooze->handle($this->user, $row->id)->id)->toBe($next->id)
        ->and(ScheduledNotification::query()->count())->toBe(2);

    $this->clock->advance("{$minutes} minutes");
    ReminderFixtures::minute();
    expect($next->refresh()->status)->toBe('sent')->and(plannedNotices())->toBe(2);
})->with([10, 25]);

it('puts off a reminder ten times and no more, and never one of somebody else, one that waits or one that is done', function (): void {
    $snooze = app(SnoozeReminder::class);
    $row = planned(['fire_at' => now()]);
    expect($snooze->handle($this->user, $row->id))->toBeNull();
    ReminderFixtures::minute();
    expect($snooze->handle(User::factory()->create(), $row->id))->toBeNull()->and($snooze->handle($this->user, 'no uuid'))->toBeNull()
        ->and($snooze->handle($this->user, (string) Str::uuid7()))->toBeNull();
    for ($i = 1; $i <= 10; $i++) {
        $row = $snooze->handle($this->user, $row->id);
        expect($row->snooze_count)->toBe($i);
        $this->clock->advance('10 minutes');
        ReminderFixtures::minute();
        expect($row->refresh()->status)->toBe('sent');
    }
    expect($snooze->handle($this->user, $row->id))->toBeNull()->and($row->refresh()->status)->toBe('sent');

    $taken = planned(['fire_at' => now(), 'status' => 'taken']);
    expect($snooze->handle($this->user, $taken->id))->toBeNull();
});
