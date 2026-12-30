<?php

declare(strict_types=1);

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReviewPages;

/* The sample of support (plan-WP-15): something to try on every desk, once, and after the pages were used a reset takes all of it. */

const WP15B_SAMPLE_TABLES = ['support_threads', 'support_messages', 'support_tasks', 'complaints', 'complaint_events', 'contact_messages'];

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

afterEach(fn () => ReviewPages::sweep());

function wp15bSampleRun(SampleAction $action): void
{
    app()->forgetScopedInstances();
    expect(app(SampleRunner::class)->run($action)->status)->toBe(SampleRunStatus::Ok);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** @return array<string, int> */
function wp15bSampleCounts(): array
{
    return array_map(fn (string $table): int => DB::table($table)->count(), array_combine(WP15B_SAMPLE_TABLES, WP15B_SAMPLE_TABLES));
}

it('has something for every desk, once, and wakes nobody', function (): void {
    wp15bSampleRun(SampleAction::Seed);
    $first = wp15bSampleCounts();
    wp15bSampleRun(SampleAction::Seed);

    expect($first)->toMatchArray(['support_threads' => 3, 'support_messages' => 4, 'support_tasks' => 1, 'complaints' => 2, 'contact_messages' => 2])->and(wp15bSampleCounts())->toBe($first)
        ->and(DB::table('complaints')->orderBy('created_at')->orderBy('id')->pluck('status')->sort()->values()->all())->toBe(['open', 'resolved'])
        ->and(DB::table('support_threads')->whereNotNull('urgent_at')->count() + DB::table('complaints')->whereNotNull('urgent_at')->count() + DB::table('contact_messages')->whereNotNull('urgent_at')->count())->toBe(0);
});

it('goes with a reset, also what was written on the pages since, and what a real person wrote stays', function (): void {
    wp15bSampleRun(SampleAction::Seed);
    $pat = User::query()->where('email', 'pat@sample.dorodi.invalid')->sole();
    app(WriteMessage::class)->handle($pat, 'One more line');
    $visit = DB::table('bookings')->where('booked_by_user_id', $pat->id)->where('status', 'completed')->value('id');
    app(FileComplaint::class)->handle($pat, 'no_show', 'Nobody came', false, $visit);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $real = User::factory()->create();
    DB::table('support_threads')->insert(['user_id' => $real->id, 'kind' => 'chat', 'status' => 'open']);

    wp15bSampleRun(SampleAction::Reset);
    expect(wp15bSampleCounts())->toBe(['support_threads' => 1, 'support_messages' => 0, 'support_tasks' => 0, 'complaints' => 0, 'complaint_events' => 0, 'contact_messages' => 0]);

    wp15bSampleRun(SampleAction::Seed);
    expect(DB::table('complaints')->count())->toBe(2);
});
