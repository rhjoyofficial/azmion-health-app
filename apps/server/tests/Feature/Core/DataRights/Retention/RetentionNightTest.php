<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\DeviceSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SmallAccount;

/*
 * The engine of the nightly deletion (plan-WP-25 decisions 7 to 9), proven with the devices (retention.device_sessions.days_after_revoke,
 * 365 days). Nothing goes before a run has counted it: the first night only counts, and so does the night after the value was changed.
 */

const W25_DEVICES = 'foundation.devices';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-06-01 20:00:00');
});

/** A device signed out for good this many days before the clock, with its person. */
function w25_device(int $daysAgo, ?User $user = null): DeviceSession
{
    $user ??= Person::factory()->create()->user;
    $at = CarbonImmutable::now()->subDays($daysAgo);

    return DeviceSession::factory()->create(['user_id' => $user->id, 'revoked_at' => $at, 'created_at' => $at, 'last_seen_at' => $at]);
}

function w25_night(string $rule = W25_DEVICES, bool $countOnly = false): RetentionRun
{
    app()->forgetScopedInstances();
    $runs = app(RetentionNight::class)->run($rule, $countOnly);

    return $runs[0]->refresh();
}

function w25_nextDay(int $hours = 24): void
{
    test()->clock->advance("{$hours} hours");
}

function w25_set(string $key, int $value): void
{
    // The audit log has months for the real year only; the clock of these tests is ahead of it.
    SmallAccount::aside(fn () => app(Partitions::class)->ensure('audit_logs', test()->clock->now(), test()->clock->now()));
    app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'A test of the retention');
    app()->forgetScopedInstances();
}

/** A rule made for a test: what it counts, and what its sweep does. */
function w25_rule(string $key, RetentionCount $count, ?Closure $sweep = null, bool $isBraked = true, RetentionStage $stage = RetentionStage::Files): RetentionRule
{
    return new class($key, $count, $sweep, $isBraked, $stage) implements RetentionRule
    {
        /** @var list<int> */
        public array $limits = [];

        public function __construct(private string $key, private RetentionCount $count, private ?Closure $sweep, private bool $isBraked, private RetentionStage $stage) {}

        public function key(): string
        {
            return $this->key;
        }

        public function setting(): string
        {
            return 'retention.device_sessions.days_after_revoke';
        }

        public function stage(): RetentionStage
        {
            return $this->stage;
        }

        public function isBraked(): bool
        {
            return $this->isBraked;
        }

        public function count(RetentionTerm $term): RetentionCount
        {
            return $this->count;
        }

        public function finish(RetentionTerm $term): void {}

        public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
        {
            $this->limits[] = $limit;

            return $this->sweep === null ? new RetentionSwept($limit, 0, 'the last one') : ($this->sweep)($after, $limit);
        }
    };
}

function w25_rules(RetentionRule ...$rules): void
{
    app()->bind(RetentionRules::class, fn (): RetentionRules => new RetentionRules(array_values($rules)));
}

it('only counts in the first night, and in the second takes what is past its days and nothing else', function (): void {
    $over = w25_device(366);
    $young = w25_device(362);
    $open = DeviceSession::factory()->create(['user_id' => $over->user_id]);

    $first = w25_night();
    expect($first->only(['status', 'reason', 'due', 'held', 'total', 'deleted', 'rule_value']))
        ->toBe(['status' => 'counted', 'reason' => 'new_value', 'due' => 1, 'held' => 0, 'total' => 3, 'deleted' => 0, 'rule_value' => '365'])
        ->and(DeviceSession::query()->count())->toBe(3);

    w25_nextDay();
    $second = w25_night();
    expect($second->only(['status', 'due', 'deleted', 'files']))->toBe(['status' => 'done', 'due' => 1, 'deleted' => 1, 'files' => 0])
        ->and($second->finished_at)->not->toBeNull()
        ->and(DeviceSession::query()->orderBy('id')->pluck('id')->all())->toBe([$young->id, $open->id])
        ->and(User::query()->whereKey($over->user_id)->exists())->toBeTrue();

    $lines = DB::table('deletion_logs')->where('trigger', 'retention')->get();
    expect($lines)->toHaveCount(1)
        ->and((array) $lines[0])->toMatchArray(['data_type' => 'device_sessions', 'record_id' => $over->id, 'method' => 'deleted',
            'rule_key' => 'retention.device_sessions.days_after_revoke', 'rule_value' => '365', 'files_deleted' => 0, 'job_run_id' => $second->id,
            'person_id' => Person::query()->where('user_id', $over->user_id)->value('id')]);

    w25_nextDay();
    expect(w25_night()->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 0, 'deleted' => 0]);
});

it('takes a row on the first night after its last day, not on the last day itself', function (): void {
    $device = w25_device(364);
    w25_night();
    w25_nextDay(23);
    expect(w25_night()->deleted)->toBe(0)->and($device->fresh())->not->toBeNull();
    w25_nextDay(2);
    expect(w25_night()->deleted)->toBe(1)->and($device->fresh())->toBeNull();
});

it('keeps everything of a person under a legal hold and says how much that is; after the release it goes', function (): void {
    $kept = w25_device(500);
    $person = Person::query()->where('user_id', $kept->user_id)->firstOrFail();
    $hold = LegalHold::factory()->create(['person_id' => $person->id]);
    w25_device(500);
    w25_night();
    w25_nextDay();

    expect(w25_night()->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 1, 'deleted' => 1])
        ->and(DeviceSession::query()->pluck('id')->all())->toBe([$kept->id]);

    $hold->forceFill(['released_at' => CarbonImmutable::now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The case is closed'])->save();
    w25_nextDay();
    expect(w25_night()->only(['held', 'deleted']))->toBe(['held' => 0, 'deleted' => 1]);
});

it('only counts when asked to, and such a count by hand opens nothing before twelve hours', function (): void {
    w25_device(500);
    expect(w25_night(countOnly: true)->only(['status', 'reason', 'due', 'deleted']))->toBe(['status' => 'counted', 'reason' => 'asked', 'due' => 1, 'deleted' => 0]);
    w25_nextDay(11);
    expect(w25_night()->only(['status', 'reason']))->toBe(['status' => 'counted', 'reason' => 'new_value']);
    w25_nextDay(2);
    expect(w25_night()->only(['status', 'deleted']))->toBe(['status' => 'done', 'deleted' => 1]);
});

it('only counts in the night after the value was changed, also when it was longer once before', function (): void {
    w25_device(200);
    w25_night();
    w25_nextDay();
    w25_night();

    w25_set('retention.device_sessions.days_after_revoke', 100);
    w25_nextDay();
    expect(w25_night()->only(['status', 'reason', 'rule_value', 'due', 'deleted']))
        ->toBe(['status' => 'counted', 'reason' => 'new_value', 'rule_value' => '100', 'due' => 1, 'deleted' => 0]);

    w25_set('retention.device_sessions.days_after_revoke', 365);
    w25_nextDay();
    // Counted with 365 before, but with another value since: it counts again.
    expect(w25_night()->reason)->toBe('new_value')->and(DeviceSession::query()->count())->toBe(1);
});

it('deletes nothing above the brake: more rows than allowed, or a larger part of the table', function (int $due, int $total, array $settings, ?string $reason): void {
    foreach ($settings as $key => $value) {
        w25_set($key, $value);
    }
    $rule = w25_rule('test.big', new RetentionCount($due, 0, $total));
    w25_rules($rule);
    w25_night('test.big');
    w25_nextDay();
    $run = w25_night('test.big');

    expect($run->only(['status', 'reason', 'due', 'deleted']))
        ->toBe($reason === null ? ['status' => 'done', 'reason' => null, 'due' => $due, 'deleted' => $due] : ['status' => 'stopped', 'reason' => $reason, 'due' => $due, 'deleted' => 0])
        ->and($rule->limits === [])->toBe($reason !== null);
})->with([
    'as many rows as allowed' => [5000, 1_000_000, [], null],
    'one more' => [5001, 1_000_000, [], 'brake_rows'],
    'two in a hundred' => [100, 5000, [], null],
    'a little more' => [101, 5000, [], 'brake_percent'],
    'a small table: ten rows are never too many' => [10, 10, [], null],
    'eleven of eleven are' => [11, 11, [], 'brake_percent'],
    'the settings say how much' => [60, 1000, ['retention.brake_rows' => 100, 'retention.brake_percent' => 5], 'brake_percent'],
]);

it('has no brake for rows a machine wrote, which go by the thousand every night', function (): void {
    w25_rules(w25_rule('test.machine', new RetentionCount(43_200, 0, 1_300_000), isBraked: false));
    w25_night('test.machine');
    w25_nextDay();
    expect(w25_night('test.machine')->only(['status', 'deleted']))->toBe(['status' => 'done', 'deleted' => 43_200]);
});

it('goes in batches of 200, never takes more than it counted, and goes on behind the last row it looked at', function (): void {
    $seen = [];
    $rule = w25_rule('test.batches', new RetentionCount(450, 3, 100_000), function (?string $after, int $limit) use (&$seen): RetentionSwept {
        $seen[] = $after;

        return new RetentionSwept(min($limit, 199), 2, 'after-'.count($seen));
    });
    w25_rules($rule);
    w25_night('test.batches');
    w25_nextDay();
    $run = w25_night('test.batches');

    expect($run->only(['status', 'deleted', 'files']))->toBe(['status' => 'done', 'deleted' => 450, 'files' => 6])
        ->and($rule->limits)->toBe([200, 200, 52])
        ->and($seen)->toBe([null, 'after-1', 'after-2']);
});

it('goes on with the next rule when one breaks, and says so', function (): void {
    w25_rules(
        w25_rule('test.broken', new RetentionCount(1, 0, 100), fn () => throw new RuntimeException('the table is away')),
        w25_rule('test.well', new RetentionCount(1, 0, 100)),
    );
    app(RetentionNight::class)->run();
    w25_nextDay();
    $runs = collect(app(RetentionNight::class)->run())->mapWithKeys(fn (RetentionRun $run): array => [$run->rule => $run->refresh()->only(['status', 'reason', 'deleted'])]);

    expect($runs->all())->toBe(['test.broken' => ['status' => 'failed', 'reason' => 'error', 'deleted' => 0], 'test.well' => ['status' => 'done', 'reason' => null, 'deleted' => 1]]);
});

it('works in the order files, health record, contact data, login', function (): void {
    w25_rules(...array_map(fn (RetentionStage $stage): RetentionRule => w25_rule('test.'.strtolower($stage->name), new RetentionCount(0, 0, 0), stage: $stage),
        [RetentionStage::Login, RetentionStage::Contact, RetentionStage::HealthRecord, RetentionStage::Files]));

    expect(array_map(fn (RetentionRun $run): string => $run->rule, app(RetentionNight::class)->run()))
        ->toBe(['test.files', 'test.healthrecord', 'test.contact', 'test.login']);
});

it('never runs one rule twice at once; a run without a sign for two hours is ended and taken up again', function (): void {
    w25_device(500);
    w25_night();
    w25_nextDay();
    $other = RetentionRun::query()->create(['rule' => W25_DEVICES, 'setting' => 'retention.device_sessions.days_after_revoke', 'rule_value' => '365', 'status' => 'running',
        'started_at' => CarbonImmutable::now()->subHours(3), 'seen_at' => CarbonImmutable::now()->subMinutes(119)]);

    expect(app(RetentionNight::class)->run(W25_DEVICES))->toBe([])->and(DeviceSession::query()->count())->toBe(1);

    w25_nextDay(1);
    expect(w25_night()->only(['status', 'deleted']))->toBe(['status' => 'done', 'deleted' => 1])
        ->and($other->refresh()->only(['status', 'reason']))->toBe(['status' => 'failed', 'reason' => 'no_sign']);
});

it('is what the nightly command does, and the command prints every rule', function (): void {
    w25_device(500);
    $this->artisan('retention:run', ['--count' => true])->expectsOutputToContain('foundation.devices: counted, 1 due, 0 held')->assertSuccessful();
    w25_nextDay();
    $this->artisan('retention:run')->expectsOutputToContain('foundation.devices: done, 1 due, 0 held, 1 deleted')->assertSuccessful();
    $this->artisan('retention:run', ['--rule' => 'no.such'])->assertFailed();
});
