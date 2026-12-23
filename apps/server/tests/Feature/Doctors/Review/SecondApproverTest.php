<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * `doctors.approval.second_approver` (plan-WP-11 decision 21): two different people, in one round, or nobody is approved.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates('doctor.application_approved', 'security.doctor_approved');
    ReviewFixtures::setting('doctors.approval.second_approver', true);
    $this->first = AccessFixtures::staff(['ML']);
    $this->second = AccessFixtures::staff(['ML']);
    $this->doctor = ReviewFixtures::application();
    /** @param array<string, array<string, string|null>>|null $choices */
    $this->decide = function (User $by, string $decision = 'approve', ?array $choices = null, ?string $reason = null): string {
        AccessFixtures::signIn($by);
        $this->clock->advance('1 minute');

        return app(DecideApplication::class)->handle($by, $this->doctor->id, $decision, ReviewFixtures::ticks(),
            array_map(CredentialChoice::from(...), $choices ?? ReviewFixtures::choices($this->doctor)), $reason, ReviewFixtures::version('doctors', $this->doctor->id));
    };
});

function wp11b_registration(Doctor $doctor): DoctorCredential
{
    return DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'bmdc_registration')->sole();
}

it('writes the first yes down and approves nobody', function (): void {
    expect(($this->decide)($this->first))->toBe('under_review');

    expect($this->doctor->refresh()->only(['status', 'is_bookable', 'approved_by']))->toBe(['status' => 'under_review', 'is_bookable' => false, 'approved_by' => null])
        ->and(DoctorCredential::query()->where('doctor_id', $this->doctor->id)->where('status', '<>', 'pending')->exists())->toBeFalse()
        ->and(DB::table('user_roles')->where('user_id', $this->doctor->user_id)->exists())->toBeFalse()
        ->and(ReviewFixtures::notices($this->doctor->user_id))->toBe([])
        ->and(DoctorApprovalReview::query()->where('doctor_id', $this->doctor->id)->sole()->reviewer_id)->toBe($this->first->id);
});

it('does not take the second yes from the same person', function (): void {
    ($this->decide)($this->first);

    expect(ReviewFixtures::refusal(fn () => ($this->decide)($this->first)))->toBe(['second_approver_must_differ', 409])
        ->and($this->doctor->refresh()->status)->toBe('under_review');
});

it('approves with the yes of another person: what that one types wins, the rest comes from the first', function (): void {
    $choices = ReviewFixtures::choices($this->doctor, ['bmdc_registration' => ['expires_on' => '2029-01-31'], 'background' => ['note' => 'read by the first']]);
    ($this->decide)($this->first, choices: $choices);
    $registration = wp11b_registration($this->doctor);

    expect(($this->decide)($this->second, choices: [$registration->id => ['decision' => 'verified', 'expires_on' => '2028-12-31']]))->toBe('approved')
        ->and($this->doctor->refresh()->approved_by)->toBe($this->second->id)
        ->and($this->doctor->is_bookable)->toBeTrue()
        ->and(wp11b_registration($this->doctor)->expires_on?->format('Y-m-d'))->toBe('2028-12-31')
        ->and(DoctorCredential::query()->where('doctor_id', $this->doctor->id)->where('type', 'background')->sole()->check_note)->toBe('read by the first')
        ->and(DoctorApprovalReview::query()->where('doctor_id', $this->doctor->id)->count())->toBe(2);
});

it('asks every question again for the second yes', function (): void {
    ($this->decide)($this->first, choices: ReviewFixtures::choices($this->doctor, ['bmdc_registration' => ['expires_on' => '2027-01-20']]));
    $this->clock->advance('10 days');

    expect(ReviewFixtures::refusal(fn () => ($this->decide)($this->second, choices: [])))->toBe(['credential_ended', 422])
        ->and($this->doctor->refresh()->status)->toBe('under_review');
});

it('does not carry a yes into the next round', function (): void {
    ($this->decide)($this->first);
    ($this->decide)($this->second, 'request_changes', [], 'A new photo, please.');
    $this->clock->advance('1 hour');
    // The doctor sends it again: SubmitApplication is group A's.
    $this->doctor->refresh()->fill(['submitted_at' => $this->clock->now()])->transitionTo('applied');

    expect(($this->decide)($this->second))->toBe('under_review')
        ->and(($this->decide)($this->first))->toBe('approved');
});

it('goes by the setting of the moment', function (): void {
    ($this->decide)($this->first);
    ReviewFixtures::setting('doctors.approval.second_approver', false);

    expect(($this->decide)($this->first))->toBe('approved');
});
