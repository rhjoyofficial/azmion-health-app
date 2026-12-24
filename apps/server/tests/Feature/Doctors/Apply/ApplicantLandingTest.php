<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApplicantLanding;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * Where a doctor login goes on the console (plan-WP-11 decision 4): an applicant holds no role, so the console home would
 * answer 403; the own application is the only page of the console that opens.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->landing = app(ApplicantLanding::class);
});

it('sends an applicant to the application, in every status before the approval', function (string $status): void {
    $doctor = ApplyFixtures::applicant($status);

    expect($this->landing->landingFor($doctor->user, 'console'))->toBe('/console/application');
})->with(['draft', 'applied', 'under_review', 'changes_requested', 'rejected']);

it('leaves everybody else where they were', function (): void {
    $approved = ApplyFixtures::doctor();
    $left = ApplyFixtures::doctor('left');
    $noRow = FactorsFixtures::user([], kind: 'doctor');
    $erased = ApplyFixtures::applicant('rejected');
    Doctor::query()->whereKey($erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00', 'full_name' => 'Erased']);

    expect($this->landing->landingFor($approved->user, 'console'))->toBeNull()
        ->and($this->landing->landingFor($left->user, 'console'))->toBeNull()
        ->and($this->landing->landingFor($noRow, 'console'))->toBeNull()
        ->and($this->landing->landingFor($erased->user, 'console'))->toBeNull()
        ->and($this->landing->landingFor(FactorsFixtures::user(['OPS'], kind: 'staff'), 'console'))->toBeNull()
        ->and($this->landing->landingFor(ApplyFixtures::applicant()->user, 'admin'))->toBeNull();
});

it('is where a real sign-in ends', function (): void {
    $doctor = ApplyFixtures::applicant();

    FlowsFixtures::webSignIn($doctor->user, 'console');

    ApplyFixtures::page('/console/application')->assertOk();
});
