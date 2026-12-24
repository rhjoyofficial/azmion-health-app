<?php

declare(strict_types=1);

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Http\Support\ShiftSwapView;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReviewPages;
use Tests\Support\SwapFixtures;

/*
 * Two swap requests in the sample data (plan-WP-11 decision 49, group E2), so that every side of it can be tried with the
 * sample logins: DUT gave a seat up, SUP and OPS can decide it, and a colleague asks DUT to take over a seat.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->login = fn (string $code): User => User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->sole();
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

function wp11e2_sample(SampleAction $action): void
{
    expect(app(SampleRunner::class)->run($action)->status)->toBe(SampleRunStatus::Ok);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED'); // as at the start of the transaction of the next run
}

it('shows each sample login its side, and both requests can go through', function (): void {
    wp11e2_sample(SampleAction::Seed);
    $view = app(ShiftSwapView::class);

    expect($view->open(($this->login)('OPS')))->toHaveCount(2)
        ->and($view->decisions(($this->login)('SUP')))->toHaveCount(2)
        ->and($view->asks(($this->login)('DUT')))->toHaveCount(1);

    $mine = DutyShiftSwapRequest::query()->where('requested_by', ($this->login)('DUT')->id)->sole();
    $theirs = DutyShiftSwapRequest::query()->whereNotNull('to_doctor_id')->sole();
    expect(SwapFixtures::approve(($this->login)('OPS'), $mine, $theirs->member?->doctor)->status)->toBe('approved')
        ->and(SwapFixtures::answer($theirs, $theirs->colleague)->colleague_answer)->toBe('accepted')
        ->and(SwapFixtures::approve(($this->login)('SUP'), $theirs)->status)->toBe('approved');
});

it('is seeded again the same day without a change, and on the day of those shifts without a clash', function (): void {
    wp11e2_sample(SampleAction::Seed);
    $ids = DB::table('duty_shift_swap_requests')->orderBy('id')->pluck('id')->all();
    wp11e2_sample(SampleAction::Seed);
    expect(DB::table('duty_shift_swap_requests')->orderBy('id')->pluck('id')->all())->toBe($ids);

    foreach (['2027-01-17 06:00:00', '2027-01-18 06:00:00'] as $day) {
        $this->clock->set($day);
        wp11e2_sample(SampleAction::Seed);
    }
});

it('leaves nothing behind after a reset', function (): void {
    wp11e2_sample(SampleAction::Seed);
    wp11e2_sample(SampleAction::Reset);

    foreach (['duty_shift_swap_requests', 'duty_shift_members', 'duty_shifts'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});
