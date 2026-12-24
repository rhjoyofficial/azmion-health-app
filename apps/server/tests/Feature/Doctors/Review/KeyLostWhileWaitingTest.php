<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Review\SetApplicationRetention;
use App\Modules\Doctors\Actions\Review\StartReview;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\ReviewFixtures;

/*
 * A reviewer whose role was taken away while the save waited for the row (ReviewGuard::stillHolds, plan-WP-11 decision 20):
 * the Gate still says yes from its memory, the tables say that the role is gone. Every other Action of the review has this
 * in its own test.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->reviewer = AccessFixtures::actor(['ML']);
    FactorsFixtures::permissions(PermissionKeys::all());
    DB::table('user_roles')->where('user_id', $this->reviewer->id)->update(['revoked_at' => '2027-01-15 05:00:00+00']);
});

it('starts no review', function (): void {
    $doctor = ReviewFixtures::application();

    expect(fn () => app(StartReview::class)->handle($this->reviewer, $doctor->id, ReviewFixtures::version('doctors', $doctor->id)))->toThrow(AuthorizationException::class)
        ->and($doctor->refresh()->status)->toBe('applied')
        ->and(AccessFixtures::audits('doctor.status_changed'))->toBe([]);
});

it('moves no day of a rejected application', function (): void {
    $doctor = ReviewFixtures::application('rejected');
    DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'under_review', 'to_status' => 'rejected',
        'changed_at' => '2027-01-10 06:00:00+00', 'changed_by' => $this->reviewer->id, 'reason' => 'not complete']);

    expect(fn () => app(SetApplicationRetention::class)->handle($this->reviewer, $doctor->id, null, '2028-01-15', 'agreed by phone', ReviewFixtures::version('doctors', $doctor->id)))
        ->toThrow(AuthorizationException::class)
        ->and($doctor->refresh()->erase_after)->toBeNull()
        ->and(AccessFixtures::audits('doctor.application_retention_changed'))->toBe([]);
});
