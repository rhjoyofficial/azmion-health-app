<?php

declare(strict_types=1);

use App\Core\DataRights\Retention\RetentionPlan;
use App\Core\DataRights\Retention\RetentionRules;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\Support\AccessFixtures;

/*
 * Nothing is forgotten (plan-WP-25 decision 7): every setting that says how long something is kept has a rule of the nightly run, a job
 * of its own that runs, or a line in "not yet" with the day it can first come due.
 */

beforeEach(fn () => AccessFixtures::boot());

/** @return list<string> */
function w25s_settings(): array
{
    return array_values(array_filter(array_column(require database_path('data/settings-catalogue.php'), 'key'),
        fn (string $key): bool => str_starts_with($key, 'retention.') && ! str_starts_with($key, 'retention.brake_')));
}

it('has one answer for every retention setting, and none for a setting that is not there', function (): void {
    $plan = app(RetentionPlan::class);
    $rules = array_values(array_unique(array_map(fn ($rule): string => $rule->setting(), app(RetentionRules::class)->all())));
    $jobs = array_keys($plan->jobs());
    $notYet = array_keys($plan->notYet());
    $answers = [...$rules, ...$jobs, ...array_diff($notYet, $rules, $jobs)];

    expect(array_values(array_diff(w25s_settings(), $answers)))->toBe([], 'settings nothing answers for')
        ->and(array_values(array_diff([...$answers, ...$notYet], w25s_settings())))->toBe([], 'answers for a setting that is not there');
});

it('names only jobs and commands that stand in the schedule', function (): void {
    $scheduled = collect(app(Schedule::class)->events())->map(fn ($event): string => $event->description.' '.$event->command)->implode("\n");
    foreach (app(RetentionPlan::class)->jobs() as $setting => $by) {
        expect(str_contains($scheduled, $by))->toBeTrue("{$setting}: {$by} stands in no schedule");
        if (class_exists($by)) {
            expect(is_subclass_of($by, ShouldQueue::class))->toBeTrue($by);
        }
    }
    expect(str_contains($scheduled, 'retention:run'))->toBeTrue()
        ->and(app(RetentionPlan::class)->jobs()['retention.accounts.years_after_close'])->toBe(RunDueDeletionsJob::class);
});

it('says of each line "not yet" what waits, and warns before the first day comes', function (): void {
    $plan = app(RetentionPlan::class);
    foreach ($plan->notYet() as $setting => $line) {
        expect($line['what'])->not->toBe('', $setting)->and($line['first']->greaterThan(CarbonImmutable::parse('2027-06-01')))->toBeTrue($setting);
    }

    expect($plan->comesDue(CarbonImmutable::parse('2027-01-15')))->toBe([])
        ->and($plan->comesDue(CarbonImmutable::parse('2030-12-02')))->toContain('retention.complaints.years')
        ->and($plan->comesDue(CarbonImmutable::parse('2030-11-30')))->not->toContain('retention.complaints.years');
});
