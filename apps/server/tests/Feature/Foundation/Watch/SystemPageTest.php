<?php

declare(strict_types=1);

use App\Core\DataRights\Retention\RetentionNight;
use App\Modules\Foundation\Actions\ShowSystem;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Models\ServiceCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\TextFixtures;

/*
 * AD-59 (FR-FND-07, plan-WP-26 part 26g): what is red and since when, what was red before, who was told, and "I have seen it".
 */

const SYSTEM_PAGE = '/admin/system';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    AccessFixtures::profile($this->admin, 'Admin One');
    /** What the watch saw so many minutes ago. */
    $this->saw = fn (string $service, bool $isWell, int $minutesAgo = 0, ?string $detail = null) => ServiceCheck::query()->create([
        'service' => $service, 'checked_at' => $this->clock->now()->subMinutes($minutesAgo), 'ok' => $isWell, 'detail' => $detail]);
});

/** @return array<string, mixed> */
function systemPage(string $query = ''): array
{
    return TextFixtures::page(SYSTEM_PAGE.$query, 'admin/system/index', 'SystemPage', 'pages/admin/system/types.ts');
}

/** @return array<string, mixed> */
function systemPart(string $service): array
{
    return collect(systemPage()['services'])->firstOrFail('service', $service);
}

it('says of each service how it is now, the red ones first, and since when', function (): void {
    RightsFixtures::panel($this->admin);
    ($this->saw)('database', true);
    ($this->saw)('mail', true, 1);
    ($this->saw)('mail', false, 0, 'Cannot reach mail:25');
    ($this->saw)('calls', false, 0, 'Connection refused');
    ServiceAlarm::factory()->create(['service' => 'calls', 'started_at' => $this->clock->now()->subHours(2), 'told_at' => $this->clock->now()->subMinutes(5)]);
    $page = systemPage();

    expect(array_slice(array_column($page['services'], 'state', 'service'), 0, 2))->toBe(['calls' => 'red', 'mail' => 'once'])
        ->and(systemPart('database'))->toMatchArray(['state' => 'well', 'since' => null, 'detail' => null])
        ->and(systemPart('calls'))->toMatchArray(['since' => $this->clock->now()->subHours(2)->setTimezone('Asia/Dhaka')->toIso8601String(), 'detail' => 'Connection refused'])
        // Nobody has asked it: that is no green.
        ->and(systemPart('storage')['state'])->toBe('unknown')
        ->and($page['isWatching'])->toBeTrue();
});

it('asks no service itself: a dead one would hold up the page', function (): void {
    RightsFixtures::panel($this->admin);
    Http::preventStrayRequests();
    Http::fake();
    systemPage();

    Http::assertNothingSent();
});

it('says when nobody looks any more', function (): void {
    RightsFixtures::panel($this->admin);
    expect(systemPage())->toMatchArray(['isWatching' => false, 'watchedAt' => null]);
    ($this->saw)('database', true, 4);

    expect(systemPage())->toMatchArray(['isWatching' => false, 'watchedAt' => $this->clock->now()->subMinutes(4)->setTimezone('Asia/Dhaka')->toIso8601String()])
        ->and(systemPart('database')['state'])->toBe('unknown');
});

it('says who was told, which way and whether it went, with the number of a phone hidden', function (): void {
    RightsFixtures::panel($this->admin);
    $alarm = ServiceAlarm::factory()->create(['service' => 'calls', 'told_at' => $this->clock->now()]);
    $row = ['service_alarm_id' => $alarm->id, 'what' => 'red', 'told_at' => $this->clock->now()];
    DB::table('service_alarm_notices')->insert($row + ['way' => 'app', 'outcome' => 'sent', 'user_id' => $this->admin->id]);
    DB::table('service_alarm_notices')->insert($row + ['way' => 'sms', 'outcome' => 'skipped', 'phone_mask' => '+88019*****01']);

    expect(systemPage()['open'][0])->toMatchArray(['service' => 'calls', 'endedAt' => null])
        ->and(systemPage()['open'][0]['told'])->toEqualCanonicalizing([
            ['who' => 'Admin One', 'way' => 'app', 'hasGone' => true, 'times' => 1],
            ['who' => '+88019*****01', 'way' => 'sms', 'hasGone' => false, 'times' => 1],
        ]);
});

it('keeps the history, newest first, page by page', function (): void {
    RightsFixtures::panel($this->admin);
    foreach (range(1, 25) as $hour) {
        ServiceAlarm::factory()->create(['service' => 'mail', 'started_at' => $this->clock->now()->subHours($hour), 'ended_at' => $this->clock->now()->subHours($hour)->addMinutes(3)]);
    }
    $first = systemPage()['rows'];
    parse_str((string) parse_url((string) $first['links']['next'], PHP_URL_QUERY), $next);

    expect($first['data'])->toHaveCount(20)->and(systemPage('?'.http_build_query($next))['rows']['data'])->toHaveCount(5)
        ->and($first['data'][0]['startedAt'])->toBe($this->clock->now()->subHour()->setTimezone('Asia/Dhaka')->toIso8601String());
});

it('shows the last copy and the last restore only to whoever may see the backups', function (): void {
    BackupRun::factory()->create(['kind' => 'db_full', 'status' => 'ok', 'started_at' => $this->clock->now()->subHours(5), 'finished_at' => $this->clock->now()->subHours(5)]);
    BackupRun::factory()->create(['kind' => 'restore_drill', 'status' => 'ok', 'started_at' => $this->clock->now()->subDays(2), 'finished_at' => $this->clock->now()->subDays(2)]);
    ($this->saw)('backup_files', false, 5);
    RightsFixtures::panel($this->admin);
    $parts = collect(systemPage()['backups'])->keyBy('part');
    expect($parts['backup_database'])->toMatchArray(['lastGoodAt' => $this->clock->now()->subHours(5)->setTimezone('Asia/Dhaka')->toIso8601String()])
        ->and($parts['backup_restore']['lastGoodAt'])->not->toBeNull()
        ->and($parts['backup_files'])->toMatchArray(['state' => 'red', 'lastGoodAt' => null]);

    RightsFixtures::panel(AccessFixtures::actor(['OPS']));
    expect(systemPage()['backups'])->toBeNull();
});

it('is for the admin and for operations, and for nobody else', function (string $role, int $status): void {
    RightsFixtures::panel(AccessFixtures::actor([$role]));
    $this->get(SYSTEM_PAGE)->assertStatus($status);
})->with([['ADM', 200], ['OPS', 200], ['FIN', 403], ['ML', 403], ['CE', 403]]);

it('lets an admin say once that it was seen, with a line in the audit log', function (): void {
    $alarm = ServiceAlarm::factory()->create(['service' => 'calls']);
    RightsFixtures::panel($this->admin);
    expect(systemPage()['open'][0]['seenUrl'])->toBe("/admin/system/alarms/{$alarm->id}/seen");
    $press = fn () => PeopleFixtures::form('post', "/admin/system/alarms/{$alarm->id}/seen", [], SYSTEM_PAGE);
    $press()->assertRedirect();
    $seen = $alarm->refresh()->seen_at;
    $this->clock->advance('1 minute');
    $press()->assertRedirect();

    expect($alarm->refresh()->seen_by)->toBe($this->admin->id)->and($alarm->seen_at->equalTo($seen))->toBeTrue()
        ->and(AccessFixtures::audits('service_alarm.seen'))->toHaveCount(1)
        ->and(systemPage()['open'][0])->toMatchArray(['seenBy' => 'Admin One', 'seenUrl' => null]);
});

it('does not let operations silence the alarm of the admins', function (): void {
    $alarm = ServiceAlarm::factory()->create(['service' => 'calls']);
    RightsFixtures::panel(AccessFixtures::actor(['OPS']));
    expect(systemPage()['open'][0]['seenUrl'])->toBeNull();
    PeopleFixtures::form('post', "/admin/system/alarms/{$alarm->id}/seen", [], SYSTEM_PAGE)->assertForbidden();

    expect($alarm->refresh()->seen_at)->toBeNull();
});

it('asks for an alarm by its id only', function (): void {
    RightsFixtures::panel($this->admin);
    PeopleFixtures::form('post', '/admin/system/alarms/'.fake()->uuid().'/seen', [], SYSTEM_PAGE)->assertNotFound();
    expect(ShowSystem::KEY)->toBe('foundation.service_status.read');
});

it('lets the nightly deletion take what is over after the days of the setting, and who was told with it', function (): void {
    $old = ServiceAlarm::factory()->create(['service' => 'mail', 'started_at' => $this->clock->now()->subDays(40), 'ended_at' => $this->clock->now()->subDays(31)]);
    DB::table('service_alarm_notices')->insert(['service_alarm_id' => $old->id, 'what' => 'red', 'way' => 'app', 'outcome' => 'sent', 'user_id' => $this->admin->id, 'told_at' => $this->clock->now()->subDays(40)]);
    $open = ServiceAlarm::factory()->create(['service' => 'calls', 'started_at' => $this->clock->now()->subDays(40)]);
    // A night counts first and deletes in the next one.
    foreach (['1 minute', '1 day'] as $wait) {
        $this->clock->advance($wait);
        app(RetentionNight::class)->run('foundation.service_checks');
    }

    expect(ServiceAlarm::query()->pluck('id')->all())->toBe([$open->id])->and(DB::table('service_alarm_notices')->count())->toBe(0);
});
