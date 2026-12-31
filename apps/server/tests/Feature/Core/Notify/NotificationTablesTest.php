<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Notifier;
use App\Core\Time\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Core\Notify\NotifyFixtures as F;

/*
 * What the database itself enforces on notification_templates and notifications (spec/02 section 10).
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
});

function refusedBy(callable $change, string $message): void
{
    expect(fn () => DB::transaction($change))->toThrow(QueryException::class, $message);
}

it('freezes a published template: only retiring it is allowed, and retired never changes', function (): void {
    $id = F::template('in_app', 'en', 'Booking confirmed for {{starts}}.');
    $row = fn () => DB::table('notification_templates')->where('id', $id);

    refusedBy(fn () => $row()->update(['body' => 'Changed after sending']), 'a published version is frozen');
    refusedBy(fn () => $row()->update(['status' => 'draft']), 'a published version is frozen');
    refusedBy(fn () => $row()->delete(), 'a published version is never deleted');

    $row()->update(['status' => 'retired', 'updated_at' => DB::raw('now()')]);
    refusedBy(fn () => $row()->update(['status' => 'published']), 'a retired version never changes');
    refusedBy(fn () => $row()->delete(), 'a retired version is never deleted');

    expect($row()->value('body'))->toBe('Booking confirmed for {{starts}}.');
});

it('lets a draft change and go, and keeps one published version per key, channel and language', function (): void {
    $draft = F::template('in_app', 'en', 'v2 draft', version: 2, status: 'draft');
    DB::table('notification_templates')->where('id', $draft)->update(['body' => 'v2 wording']);
    F::template('in_app', 'en', 'v1', version: 1);

    refusedBy(fn () => DB::table('notification_templates')->where('id', $draft)->update(['status' => 'published']), 'notification_templates_one_published');
    refusedBy(fn () => F::template('in_app', 'en', 'again', version: 1, status: 'draft'), 'notification_templates_version_unique');
    refusedBy(fn () => F::template('fax', 'en', 'x', version: 5), 'notification_templates_channel_check');
    refusedBy(fn () => F::template('in_app', 'fr', 'x', version: 5), 'notification_templates_locale_check');
    refusedBy(fn () => F::template('in_app', 'en', '   ', version: 5), 'notification_templates_body_check');
    refusedBy(fn () => F::template('in_app', 'en', 'x', key: 'Booking Confirmed', version: 5), 'notification_templates_key_check');

    DB::table('notification_templates')->where('id', $draft)->delete();
    expect(DB::table('notification_templates')->count())->toBe(1);
});

it('is not append-only: a notification is marked read, and retention may delete it', function (): void {
    F::seedSettings();
    F::bookingTemplates();
    $n = app(Notifier::class)->notify(User::factory()->create(), F::KEY, F::bookingValues(), channels: []);
    $row = fn () => DB::table('notifications')->where('id', $n->id);

    $row()->update(['read_at' => '2027-01-15 07:00:00+00']);
    expect(Notification::query()->sole()->read_at?->format('H:i'))->toBe('07:00');

    $row()->delete();
    expect(Notification::query()->count())->toBe(0);
});

it('refuses TRUNCATE on the table and on a month partition: rows leave by DELETE or by dropping a whole month', function (string $table): void {
    refusedBy(fn () => DB::statement("TRUNCATE {$table}"), "table {$table}: TRUNCATE refused");
})->with(['notifications', 'notifications_2027_01']);

it('refuses a delivery record or push status that does not match the channels asked for', function (): void {
    F::seedSettings();
    F::bookingTemplates();
    $n = app(Notifier::class)->notify(User::factory()->create(), F::KEY, F::bookingValues(), channels: []);
    $row = fn () => DB::table('notifications')->where('id', $n->id);

    refusedBy(fn () => $row()->update(['delivered_channels' => '{in_app,sms}']), 'notifications_delivered_channels_check');
    refusedBy(fn () => $row()->update(['push_status' => 'sent']), 'notifications_push_status_present_check');
    refusedBy(fn () => $row()->update(['channels' => '{}']), 'notifications_channels_check');
    refusedBy(fn () => $row()->update(['channels' => '{in_app,fax}']), 'notifications_channels_check');
    refusedBy(fn () => $row()->update(['data' => '[]']), 'notifications_data_check');
});

it('is partitioned monthly with no default partition, and a new month gets the indexes', function (): void {
    $created = app(Partitions::class)->ensure('notifications', CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-05-01'));
    expect($created)->toBe(['notifications_2031_05']);

    $indexes = DB::table('pg_indexes')->where('tablename', 'notifications_2031_05')->pluck('indexdef')->implode("\n");
    expect($indexes)->toContain('(user_id, created_at DESC)')
        ->and($indexes)->toContain('(user_id) WHERE (read_at IS NULL)')
        ->and($indexes)->toContain('(id, created_at)');

    $default = DB::selectOne("SELECT p.partdefid AS d FROM pg_partitioned_table p JOIN pg_class c ON c.oid = p.partrelid WHERE c.relname = 'notifications'");
    expect((int) $default->d)->toBe(0);
});

it('is in the scheduled partition run', function (): void {
    // 2031, like PartitionsTest: a race test may have left the months of 2027 behind for good.
    TestClock::install('2031-01-15 06:00:00');
    expect(config('core.partitions.tables'))->toHaveKey('notifications', 'created_at')
        ->and(app(Partitions::class)->ensureAll(3))->toContain('notifications_2031_04');
});
