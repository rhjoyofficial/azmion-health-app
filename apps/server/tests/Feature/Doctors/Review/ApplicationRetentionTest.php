<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\SetApplicationRetention;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\RejectionDays;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * How long one rejected application is kept, and when it may come back (plan-WP-11 decision 11; group B). The settings of
 * the test: again after 30 days, erased after 180, never longer than 2 years. "Now" is noon in Dhaka on 15 January 2027.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::setting('doctors.reapply_after_days', 30);
    ReviewFixtures::setting('retention.doctor_applications.rejected_days', 180);
    ReviewFixtures::setting('retention.doctor_applications.max_keep_years', 2);
    $this->reviewer = AccessFixtures::actor(['ML']);
});

/** Rejected on 10 January 2027 at 06:00 UTC, noon in Dhaka. */
function wp11b_rejected(): Doctor
{
    $doctor = ReviewFixtures::application('rejected');
    DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'under_review', 'to_status' => 'rejected',
        'changed_at' => '2027-01-10 06:00:00+00', 'changed_by' => test()->reviewer->id, 'reason' => 'not complete']);

    return $doctor;
}

function wp11b_keep(Doctor $doctor, ?string $reapply, ?string $erase, string $reason = 'agreed by phone', ?User $by = null, ?string $version = null): void
{
    app(SetApplicationRetention::class)->handle($by ?? test()->reviewer, $doctor->id, $reapply, $erase, $reason, $version ?? ReviewFixtures::version('doctors', $doctor->id));
}

function wp11b_daysOf(Doctor $doctor): ?RejectionDays
{
    return RejectionDays::of($doctor->id, app(SettingsService::class));
}

it('says the days of the settings while nobody chose others', function (): void {
    $days = wp11b_daysOf(wp11b_rejected());

    expect($days?->reapplyFrom->format('Y-m-d H:i'))->toBe('2027-02-09 06:00')
        ->and($days->eraseAfter->format('Y-m-d H:i'))->toBe('2027-07-09 06:00')
        ->and($days->latestEraseAfter->format('Y-m-d H:i'))->toBe('2029-01-10 06:00');
});

it('lets one application come back earlier and be kept longer, and keeps who said so and why', function (): void {
    $doctor = wp11b_rejected();

    wp11b_keep($doctor, '2027-01-15', '2028-12-31');

    $doctor->refresh();
    expect($doctor->reapply_allowed_from?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
        ->and($doctor->erase_after?->format('Y-m-d H:i:s'))->toBe('2028-12-30 18:00:00')
        ->and($doctor->retention_override_by)->toBe($this->reviewer->id)
        ->and($doctor->retention_override_reason)->toBe('agreed by phone')
        ->and($doctor->status)->toBe('rejected');
    $audit = AccessFixtures::audits('doctor.application_retention_changed');
    expect($audit)->toHaveCount(1)->and($audit[0]->reason)->toBe('agreed by phone');
});

it('changes one side and leaves the other', function (): void {
    $doctor = wp11b_rejected();
    wp11b_keep($doctor, null, '2027-03-01');

    expect($doctor->refresh()->reapply_allowed_from)->toBeNull()
        ->and($doctor->erase_after?->format('Y-m-d H:i:s'))->toBe('2027-02-28 18:00:00');
});

it('refuses a day that cannot stand, and writes nothing', function (?string $reapply, ?string $erase, string $code): void {
    $doctor = wp11b_rejected();

    expect(ReviewFixtures::refusal(fn () => wp11b_keep($doctor, $reapply, $erase)))->toBe([$code, 422])
        ->and($doctor->refresh()->only(['reapply_allowed_from', 'erase_after', 'retention_override_by']))
        ->toBe(['reapply_allowed_from' => null, 'erase_after' => null, 'retention_override_by' => null]);
})->with([
    'nothing chosen' => [null, null, 'retention_no_day'],
    'back yesterday' => ['2027-01-14', null, 'retention_day_past'],
    'back later than the setting says' => ['2027-02-10', null, 'retention_only_earlier'],
    'erased yesterday' => [null, '2027-01-14', 'retention_day_past'],
    // The job of this morning is over, so "today" would be a day nobody keeps.
    'erased today' => [null, '2027-01-15', 'retention_day_past'],
    'kept one day too long' => [null, '2029-01-11', 'retention_too_long'],
    'erased before the person may come back' => [null, '2027-02-08', 'retention_erased_first'],
    // It goes in the night before that day begins for anybody.
    'erased on the day the person may come back' => [null, '2027-02-09', 'retention_erased_first'],
]);

it('takes the last day the ceiling allows, the one the form names, and the page shows the day that was typed', function (): void {
    $doctor = wp11b_rejected();
    $latest = DhakaTime::date(wp11b_daysOf($doctor)->latestEraseAfter);
    wp11b_keep($doctor, null, $latest);

    expect($latest)->toBe('2029-01-10')
        ->and(DhakaTime::date(wp11b_daysOf($doctor)->eraseAfter))->toBe('2029-01-10');
});

it('shows a stored day never later than a ceiling that was lowered meanwhile', function (): void {
    $doctor = wp11b_rejected();
    wp11b_keep($doctor, null, '2028-12-31');
    ReviewFixtures::setting('retention.doctor_applications.max_keep_years', 1);

    expect(wp11b_daysOf($doctor)?->eraseAfter->format('Y-m-d H:i'))->toBe('2028-01-10 06:00');
});

it('counts from the last rejection', function (): void {
    $doctor = wp11b_rejected();
    DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'under_review', 'to_status' => 'rejected',
        'changed_at' => '2027-01-14 06:00:00+00', 'changed_by' => $this->reviewer->id]);

    expect(wp11b_daysOf($doctor)?->rejectedAt->format('Y-m-d'))->toBe('2027-01-14');
});

it('is only for a rejected application that is still there', function (): void {
    foreach (['applied', 'under_review', 'changes_requested'] as $status) {
        $doctor = ReviewFixtures::application($status);
        expect(ReviewFixtures::refusal(fn () => wp11b_keep($doctor, null, '2027-06-01')))->toBe(['application_not_rejected', 409]);
    }
    $draft = ReviewFixtures::application('draft');
    $erased = wp11b_rejected();
    DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
    foreach ([$draft, $erased] as $doctor) {
        expect(fn () => wp11b_keep($doctor, null, '2027-06-01'))->toThrow(ModelNotFoundException::class);
    }
    expect(wp11b_daysOf($erased))->toBeNull();
});

it('needs the key, a fresh confirmation, a reason and the version of the page', function (): void {
    $doctor = wp11b_rejected();

    expect(ReviewFixtures::refusal(fn () => wp11b_keep($doctor, null, '2027-06-01', ' ')))->toBe(['reason_missing', 422])
        ->and(fn () => wp11b_keep($doctor, null, '2027-06-01', version: 'x'))->toThrow(StaleWrite::class)
        ->and(fn () => wp11b_keep($doctor, null, '2027-06-01', by: AccessFixtures::actor(['OPS'])))->toThrow(AuthorizationException::class)
        ->and(fn () => wp11b_keep($doctor, null, '2027-06-01', by: AccessFixtures::actor(['ML'], stepUp: false)))->toThrow(AuthProblem::class)
        ->and($doctor->refresh()->erase_after)->toBeNull();
});
