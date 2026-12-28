<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Notify\SnoozeReminder;
use App\Core\People\Contracts\HeldPeople;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;

/*
 * plan-WP-15 decision 40: every night the old rows of the messages end. What still waits is never old, and what somebody ordered to be
 * kept stays, with the month it lies in.
 */

beforeEach(function (): void {
    // Far enough from the first month, so that old rows have a month of their own.
    $this->clock = FlowsFixtures::boot('2027-04-15 06:00:00');
    foreach (['message_logs', 'notifications', 'audit_logs'] as $table) {
        app(Partitions::class)->ensure($table, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-04-30'));
    }
    $this->user = User::factory()->create();
    $this->person = Person::factory()->create(['user_id' => $this->user->id, 'created_by' => $this->user->id]);
});

/** @param  array<string, mixed>  $row */
function oldMessage(int $daysAgo, array $row = [], ?int $seconds = null): string
{
    return MessageLog::factory()->create(['created_at' => now()->subDays($daysAgo)->subSeconds($seconds ?? 0), ...$row])->id;
}

/** @param  array<string, mixed>  $row */
function oldNotice(int $daysAgo, array $row = []): string
{
    $id = (string) Str::uuid7();
    DB::table('notifications')->insert(['id' => $id, 'user_id' => test()->user->id, 'template_key' => 'test.notice', 'template_version' => 1, 'channels' => '{in_app}',
        'title' => 'A notice', 'body_enc' => 'x', 'data' => '{}', 'created_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s.uP'), ...$row]);

    return $id;
}

/** @return list<string> which of these are still there */
function stillThere(string $table, array $ids): array
{
    return array_values(array_intersect($ids, DB::table($table)->pluck('id')->all()));
}

it('ends messages, notices and planned reminders whose days are over, and keeps the others', function (): void {
    $messages = [oldMessage(31), oldMessage(30, seconds: 1), $kept = oldMessage(30, seconds: -1), $new = oldMessage(1)];
    MessageFixtures::setting('retention.notifications.days', 60);
    $notices = [oldNotice(61), $keptNotice = oldNotice(59)];
    $planned = fn (int $days, string $status): string => ScheduledNotification::factory()->create(['fire_at' => now()->subDays($days), 'status' => $status])->id;
    $rows = [$planned(31, 'sent'), $planned(31, 'cancelled'), $planned(31, 'failed'), $planned(31, 'snoozed'), $waits = $planned(31, 'pending'), $young = $planned(29, 'sent')];

    $this->artisan('messages:end-old')->assertSuccessful();

    expect(stillThere('message_logs', $messages))->toBe([$kept, $new])
        ->and(stillThere('notifications', $notices))->toBe([$keptNotice])
        ->and(stillThere('scheduled_notifications', $rows))->toBe([$waits, $young]);
});

it('takes an old reminder that was put off and leaves the one that came after it, which can be put off again', function (): void {
    $user = User::factory()->create();
    $planned = fn (int $days, string $status, array $row = []): ScheduledNotification => ScheduledNotification::factory()->create(['user_id' => $user->id, 'fire_at' => now()->subDays($days), 'status' => $status, ...$row]);
    $first = $planned(32, 'snoozed');
    $waits = $planned(31, 'pending', ['snooze_count' => 1, 'snoozed_from_id' => $first->id]);
    $second = $planned(31, 'snoozed');
    $told = $planned(29, 'sent', ['snooze_count' => 1, 'snoozed_from_id' => $second->id]);

    $this->artisan('messages:end-old')->assertSuccessful();

    expect(stillThere('scheduled_notifications', [$first->id, $waits->id, $second->id, $told->id]))->toBe([$waits->id, $told->id])
        ->and($waits->refresh()->only(['status', 'snooze_count', 'snoozed_from_id']))->toBe(['status' => 'pending', 'snooze_count' => 1, 'snoozed_from_id' => null]);
    $snooze = app(SnoozeReminder::class);
    $next = $snooze->handle($user, $told->id);
    expect($next)->not->toBeNull()->snooze_count->toBe(2)->snoozed_from_id->toBe($told->id)
        ->and($snooze->handle($user, $told->id)?->id)->toBe($next->id)
        // The old one is gone, as if it had never been theirs, and no second row comes of it.
        ->and($snooze->handle($user, $second->id))->toBeNull()
        ->and(ScheduledNotification::query()->where('user_id', $user->id)->count())->toBe(3);
});

it('goes by the days of the settings', function (string $setting, string $table): void {
    $write = $table === 'message_logs' ? oldMessage(...) : oldNotice(...);
    $ids = [$write(12), $write(41)];
    MessageFixtures::setting($setting, 50);
    $this->artisan('messages:end-old')->assertSuccessful();
    expect(stillThere($table, $ids))->toBe($ids);
    MessageFixtures::setting($setting, 40);
    $this->artisan('messages:end-old')->assertSuccessful();
    expect(stillThere($table, $ids))->toBe([$ids[0]]);
    MessageFixtures::setting($setting, 10);
    $this->artisan('messages:end-old')->assertSuccessful();
    expect(stillThere($table, $ids))->toBe([]);
})->with([['retention.message_logs.days', 'message_logs'], ['retention.notifications.days', 'notifications']]);

it('never ends a message that still waits, however old it is, nor its month', function (): void {
    $waits = ['status' => 'waiting', 'due_at' => now()->addHour()];
    $asked = oldMessage(100, ['status' => 'sending', 'claimed_at' => now()->subDays(100), 'due_at' => now()]);
    DB::table('message_logs')->where('id', $asked)->update(['status' => 'unknown']);
    $open = [oldMessage(100, ['status' => 'queued', 'due_at' => now()]), oldMessage(100, $waits), oldMessage(100, ['status' => 'sending', 'claimed_at' => now()]), $asked];
    $done = oldMessage(100);

    $this->artisan('messages:end-old')->assertSuccessful();

    expect(stillThere('message_logs', [...$open, $done]))->toBe($open)
        ->and(DB::scalar("SELECT to_regclass('message_logs_2027_01') IS NOT NULL"))->toBeTrue();
});

it('keeps every row of somebody under a legal hold, also one with their login alone, and the months they lie in', function (Closure $hold, array $kept): void {
    MessageFixtures::setting('retention.notifications.days', 30);
    $other = User::factory()->create();
    $otherPerson = Person::factory()->create(['user_id' => $other->id, 'created_by' => $other->id]);
    $held = $hold($this->person, $this->user);
    $about = ['person_id' => $held->id, 'user_id' => $other->id];
    $rows = [
        'message about them' => oldMessage(100, $about), 'message to their login' => oldMessage(100, ['user_id' => $held->user_id]),
        'message of another' => oldMessage(100, ['person_id' => $otherPerson->id, 'user_id' => $other->id]),
    ];
    $notices = [oldNotice(100, $about), oldNotice(100, ['user_id' => $held->user_id]), oldNotice(100, ['user_id' => $other->id])];
    $planned = array_map(fn (array $row): string => ScheduledNotification::factory()->create(['fire_at' => now()->subDays(100), 'status' => 'sent', ...$row])->id,
        [$about, ['user_id' => $held->user_id], ['user_id' => $other->id]]);
    $this->artisan('messages:end-old')->assertSuccessful();

    $pick = fn (array $ids): array => array_values(array_intersect_key(array_values($ids), array_flip($kept)));
    expect(stillThere('message_logs', array_values($rows)))->toBe($pick($rows))->and(stillThere('notifications', $notices))->toBe($pick($notices))
        ->and(stillThere('scheduled_notifications', $planned))->toBe($pick($planned))
        ->and(DB::scalar("SELECT to_regclass('message_logs_2027_01') IS NOT NULL"))->toBe($kept !== [])
        ->and(DB::scalar("SELECT to_regclass('notifications_2027_01') IS NOT NULL"))->toBe($kept !== []);
})->with([
    'a hold on the person' => [function (Person $person): Person {
        LegalHold::factory()->create(['person_id' => $person->id]);

        return $person;
    }, [0, 1]],
    'a hold on a consult of theirs' => [function (): Person {
        BookingFixtures::shop();
        [$user, $person] = BookingFixtures::signedUp();
        $booking = MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-04-20 09:00'));
        LegalHold::factory()->onConsult((string) DB::table('consults')->where('booking_id', $booking->id)->value('id'))->create();

        return $person;
    }, [0, 1]],
    'a hold that was released' => [function (Person $person, User $user): Person {
        LegalHold::factory()->create(['person_id' => $person->id, 'released_at' => now(), 'release_reason' => 'The order has ended', 'released_by' => User::factory()->kind('staff')->create()->id]);

        return $person;
    }, []],
]);

it('keeps a message about a held person whose reader was erased until the hold ends, then it goes by its age', function (): void {
    $hold = LegalHold::factory()->create(['person_id' => $this->person->id]);
    $orphan = fn (int $days): string => oldMessage($days, ['user_id' => null, 'person_id' => $this->person->id, 'to_hash' => null, 'to_masked' => null, 'provider' => null, 'status' => 'skipped', 'reason' => 'erased']);
    $rows = [$orphan(100), $young = $orphan(5)];
    $this->artisan('messages:end-old')->assertSuccessful();
    expect(stillThere('message_logs', $rows))->toBe($rows);

    $hold->forceFill(['released_at' => now(), 'release_reason' => 'The order has ended', 'released_by' => User::factory()->kind('staff')->create()->id])->save();
    $this->artisan('messages:end-old')->assertSuccessful();

    expect(stillThere('message_logs', $rows))->toBe([$young]);
});

it('deletes nothing that leads to a person when nobody says who is held, reports it once and does not end green', function (): void {
    $rows = [oldMessage(100)];
    $planned = [ScheduledNotification::factory()->create(['fire_at' => now()->subDays(100), 'status' => 'sent'])->id];
    DB::table('notice_keys')->insert(['key' => 'test.key:'.str_repeat('a', 64), 'created_at' => now()->subDays(41), 'keep_until' => now()->subDay()]);
    app()->offsetUnset(HeldPeople::class);
    Exceptions::fake();

    $this->artisan('messages:end-old')->assertFailed();

    expect(stillThere('message_logs', $rows))->toBe($rows)->and(stillThere('scheduled_notifications', $planned))->toBe($planned)
        ->and(DB::scalar("SELECT to_regclass('message_logs_2026_12') IS NOT NULL"))->toBeTrue()
        ->and(DB::table('notice_keys')->where('key', 'like', 'test.key:%')->count())->toBe(0);
    Exceptions::assertReportedCount(1);
});

it('takes what still names an erased login, however young it is, also when nobody says who is held', function (bool $isSomebodyBound): void {
    $erased = User::factory()->create();
    DB::statement("UPDATE users SET phone_enc = NULL, phone_hash = NULL, email = NULL, pin_hash = NULL, status = 'erased', erased_at = now() WHERE id = ?", [$erased->id]);
    $rows = fn (User $user): array => [
        'message_logs' => oldMessage(0, ['user_id' => $user->id, 'template_key' => 'test.message', 'status' => 'skipped', 'reason' => 'no_number', 'provider' => null, 'to_hash' => null, 'to_masked' => null]),
        'notifications' => oldNotice(0, ['user_id' => $user->id]),
        'scheduled_notifications' => ScheduledNotification::factory()->create(['user_id' => $user->id])->id,
    ];
    [$late, $theirs] = [$rows($erased), $rows($this->user)];
    if (! $isSomebodyBound) {
        app()->offsetUnset(HeldPeople::class);
        Exceptions::fake();
    }

    $run = $this->artisan('messages:end-old')->expectsOutputToContain('late message_logs: 1')
        ->expectsOutputToContain('late notifications: 1')->expectsOutputToContain('late scheduled_notifications: 1');
    $isSomebodyBound ? $run->assertSuccessful() : $run->assertFailed();
    $run->run();

    foreach ($late as $table => $id) {
        expect(stillThere($table, [$id, $theirs[$table]]))->toBe([$theirs[$table]], $table);
    }
})->with(['somebody answers for the holds' => true, 'nobody does' => false]);

it('ends the keys whose days are over and the counts of the SMS after 400 days', function (): void {
    foreach (['b' => now()->subSecond(), 'c' => now()->addSecond()] as $letter => $until) {
        DB::table('notice_keys')->insert(['key' => 'test.key:'.str_repeat($letter, 64), 'created_at' => now()->subDays(40), 'keep_until' => $until->format('Y-m-d H:i:s.uP')]);
    }
    foreach ([401, 400, 90] as $days) {
        DB::table('sms_day_pots')->insert(['day' => now()->subDays($days)->toDateString(), 'pot' => 'normal']);
    }
    $this->artisan('messages:end-old')->assertSuccessful();

    expect(DB::table('notice_keys')->where('key', 'like', 'test.key:%')->pluck('key')->all())->toBe(['test.key:'.str_repeat('c', 64)])
        ->and(DB::table('sms_day_pots')->orderBy('day')->pluck('day')->all())->toBe([now()->subDays(400)->toDateString(), now()->subDays(90)->toDateString()]);
});

it('ends more than one batch in one run, drops the empty months and leaves the month of today', function (): void {
    $id = oldMessage(100);
    DB::insert("INSERT INTO message_logs SELECT (jsonb_populate_record(one, jsonb_build_object('id', uuidv7()))).* FROM message_logs one, generate_series(1, 2100) WHERE one.id = ?", [$id]);
    $held = Person::factory()->create();
    LegalHold::factory()->create(['person_id' => $held->id]);
    $kept = oldMessage(70, ['person_id' => $held->id, 'user_id' => User::factory()->create()->id]);

    $this->artisan('messages:end-old')->expectsOutputToContain('message_logs: 2101')->expectsOutputToContain('Dropped message_logs_2027_01')->assertSuccessful();

    $months = DB::table('pg_inherits')->whereRaw("inhparent = 'message_logs'::regclass")->selectRaw('inhrelid::regclass::text AS name')->pluck('name');
    expect(DB::table('message_logs')->where('created_at', '<', now()->subDays(30))->pluck('id')->all())->toBe([$kept])
        ->and($months->all())->not->toContain('message_logs_2027_01')->toContain('message_logs_2027_02')->toContain('message_logs_2027_03')->toContain('message_logs_2027_04');
    // And a second run finds nothing to do.
    $this->artisan('messages:end-old')->expectsOutputToContain('message_logs: 0')->assertSuccessful();
});

it('reads the old rows in the order of the primary key, and the keys by their index', function (): void {
    oldMessage(100);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->artisan('messages:end-old')->assertSuccessful();
    $sent = collect(DB::getQueryLog());
    DB::disableQueryLog();
    $of = fn (string $part): array => $sent->first(fn (array $one): bool => str_contains($one['query'], $part)) ?? throw new LogicException("no statement with {$part}");
    [$messages, $keys] = [$of('DELETE FROM message_logs'), $of('DELETE FROM notice_keys')];

    expect(IndexPlan::of($messages['query'], $messages['bindings']))->toMatch('/Index Scan using message_logs_\d{4}_\d{2}_pkey on message_logs_\d{4}_\d{2} old/')->not->toContain('Seq Scan on message_logs')
        ->and(IndexPlan::of($keys['query'], $keys['bindings']))->toContain('notice_keys_keep_until_index');
});
