<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\ReleaseRetentionRun;
use App\Modules\Foundation\Jobs\RunReleasedRetentionJob;
use App\Modules\Foundation\Models\FraudSignal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\RacePair;

/*
 * The nightly deletion beside something else at the same instant (plan-WP-25, "Locks and what happens at once"): two connections that
 * commit, at READ COMMITTED and at REPEATABLE READ.
 */

const W25_SIGNALS = 'foundation.fraud_signals';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    [$this->person, $this->signal] = $this->pair->committed(function (): array {
        $person = Person::factory()->create();

        return [$person, FraudSignal::factory()->create(['subject_type' => 'person', 'subject_id' => $person->id, 'created_at' => '2024-01-01 10:00+00', 'status' => 'dismissed',
            'reviewed_by' => User::factory()->create()->id, 'reviewed_at' => '2024-01-02 10:00+00', 'decided_note' => 'One family on one phone', 'quiet_until' => '2024-02-02 10:00+00'])];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

function w25x_sweep(): int
{
    $rule = app(RetentionRules::class)->all()[W25_SIGNALS];
    $term = new RetentionTerm($rule->setting(), 2, test()->clock->now());

    return $rule->sweep($term, new ErasureRun('retention', $rule->setting(), '2', (string) Str::uuid7()), null, 200)->rows;
}

function w25x_left(): int
{
    return test()->pair->on(fn (): int => DB::table('fraud_signals')->where('id', test()->signal->id)->count());
}

it('keeps the row of a person whose legal hold is placed in the same instant', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn () => LegalHold::factory()->create(['person_id' => $this->person->id]), fn (): int => w25x_sweep());

    expect($answer)->toBe(['waited' => true, 'value' => 0, 'error' => null])->and(w25x_left())->toBe(1);
})->with(RacePair::LEVELS);

it('lets a hold wait for the batch that has the row already: it is gone, and the hold stands', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn (): int => w25x_sweep(), fn (): string => LegalHold::factory()->create(['person_id' => $this->person->id])->person_id);

    expect($answer)->toBe(['waited' => true, 'value' => $this->person->id, 'error' => null])->and(w25x_left())->toBe(0);
})->with(RacePair::LEVELS);

it('runs one rule once when two nights begin together', function (): void {
    $run = fn (): int => count(app(RetentionNight::class)->run(W25_SIGNALS, countOnly: true));
    $answer = $this->pair->race('READ COMMITTED', function (): void {
        DB::table('retention_runs')->insert(['rule' => W25_SIGNALS, 'setting' => 'retention.fraud_signals.years', 'rule_value' => '2', 'status' => 'running',
            'started_at' => '2027-01-15 06:00+00', 'seen_at' => '2027-01-15 06:00+00']);
    }, $run);

    expect($answer)->toBe(['waited' => true, 'value' => 0, 'error' => null])
        ->and($this->pair->on(fn (): int => RetentionRun::query()->where('rule', W25_SIGNALS)->count()))->toBe(1);
});

it('lets a stopped run go on once when two admins release it together: the other is told, and one job starts', function (string $level): void {
    Queue::fake();
    app()->instance(StepUpGate::class, new class implements StepUpGate
    {
        public function isFresh(): bool
        {
            return true;
        }
    });
    app()->instance(PermissionLookup::class, new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [ReleaseRetentionRun::KEY];
        }
    });
    [$ann, $ben, $run] = $this->pair->committed(fn (): array => [User::factory()->create(), User::factory()->create(), RetentionRun::query()->create([
        'rule' => W25_SIGNALS, 'setting' => 'retention.fraud_signals.years', 'rule_value' => '2', 'status' => 'stopped', 'reason' => 'brake_percent',
        'due' => 1, 'held' => 0, 'total' => 1, 'started_at' => '2027-01-15 05:00+00', 'seen_at' => '2027-01-15 05:00+00', 'finished_at' => '2027-01-15 05:00+00',
    ])]);
    $release = fn (User $admin): string => app(ReleaseRetentionRun::class)->handle($admin, $run->id, 'Looked at the list')->id;

    $answer = $this->pair->raceThenAgain($level, fn (): string => $release($ann), fn (): string => $release($ben));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'run_not_stopped'])
        ->and($this->pair->on(fn (): array => [RetentionRun::query()->findOrFail($run->id)->released_by, DB::table('audit_logs')->where('action', 'retention_run.released')->where('subject_id', $run->id)->count()]))->toBe([$ann->id, 1]);
    Queue::assertPushed(RunReleasedRetentionJob::class, 1);
})->with(RacePair::LEVELS);
