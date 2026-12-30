<?php

declare(strict_types=1);

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReviewPages;

/*
 * The calls of the sample data (plan-WP-16 decision 42): the switch is on, the consults that are over have a call with its numbers and two
 * lines, a second seed adds nothing, and a reset takes also what was made on the pages since. The seed day is that of BookingSampleTest.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

afterEach(fn () => ReviewPages::sweep());

const CALL16_SAMPLE = ['call_sessions', 'call_participants', 'call_quality_stats', 'call_messages'];

function sample16_run(SampleAction $action): void
{
    app()->forgetScopedInstances();
    expect(app(SampleRunner::class)->run($action)->status)->toBe(SampleRunStatus::Ok);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** @return array<string, int> */
function sample16_counts(): array
{
    return array_combine(CALL16_SAMPLE, array_map(fn (string $table): int => DB::table($table)->count(), CALL16_SAMPLE));
}

it('opens the door and gives every consult that is over its call, once', function (): void {
    sample16_run(SampleAction::Seed);
    $over = Consult::query()->whereNotNull('ended_at')->get();
    $counts = sample16_counts();

    expect(app(SettingsService::class)->bool('calls.enabled'))->toBeTrue()
        ->and($over)->not->toBeEmpty()->and($counts['call_sessions'])->toBe($over->count())->and($counts['call_messages'])->toBe(2 * $over->count())
        ->and($over->every(fn (Consult $one): bool => ($one->quality_summary['minutes'] ?? 0) === 12 && $one->quality_summary['worst']['quality'] === 'poor'))->toBeTrue();
    sample16_run(SampleAction::Seed);
    expect(sample16_counts())->toBe($counts);
});

it('takes everything of the calls at a reset, also what was made since', function (): void {
    sample16_run(SampleAction::Seed);
    $consult = Consult::query()->whereNotNull('ended_at')->firstOrFail();
    CallMessage::factory()->create(['consult_id' => $consult->id, 'body_enc' => 'Written on the page']);
    CallInvite::factory()->create(['consult_id' => $consult->id]);
    sample16_run(SampleAction::Reset);

    expect(sample16_counts())->toBe(array_fill_keys(CALL16_SAMPLE, 0))->and(DB::table('call_invites')->count())->toBe(0)
        ->and(DB::table('consults')->count())->toBe(0);
});
